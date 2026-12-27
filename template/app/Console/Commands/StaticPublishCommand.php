<?php

declare(strict_types=1);

namespace App\Console\Commands;

use AgentCms\Core\StaticExport\StaticExportFailed;
use AgentCms\Core\StaticExport\StaticPackage;
use AgentCms\Core\StaticPublish\InPlacePublisher;
use AgentCms\Core\StaticPublish\PublishFailed;
use AgentCms\Core\StaticPublish\SftpConnection;
use AgentCms\Core\StaticPublish\SftpRemote;
use AgentCms\Core\StaticPublish\SwitchedReleasePublisher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * 書き出した静的ファイルを SFTP で公開する（試作）。
 *
 * 途中で切れたら exit 1。**同じコマンドをもう一度流せば続きから送る**（済んだファイルは送らない）。
 */
final class StaticPublishCommand extends Command
{
    protected $signature = 'agentcms:static-publish
        {dir : agentcms:static-export が作った版のフォルダ}
        {--mode= : switch（版のフォルダごと切り替え）/ in-place（画像→HTML→削除の順送り）}
        {--overwrite : in-place で、この仕組みで置いていない・置いた後に中身が変わった・前の形の一覧で見分けが付かないファイルを、上書き（見分けが付かない物は削除も）してよい}
        {--confirm-public-dir : in-place で、public_dir の記録が無い前の形の一覧を、今の public_dir の物として引き継ぐ}';

    protected $description = 'Publish an exported static package over SFTP';

    public function handle(): int
    {
        $option = $this->option('mode');
        $mode = is_string($option) && $option !== '' ? $option : (string) config('agentcms.static.mode');

        if (! in_array($mode, ['switch', 'in-place'], true)) {
            $this->components->error('--mode は switch か in-place を指定してください');

            return self::FAILURE;
        }

        // 2 つの送信が同時に走ると、順番の約束が崩れる
        File::ensureDirectoryExists(storage_path('app/private'));
        $lock = fopen(storage_path('app/private/static-publish.lock'), 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            $this->components->error('別の送信が動いています');

            return self::FAILURE;
        }

        $dir = $this->argument('dir');

        try {
            $package = StaticPackage::open(is_string($dir) ? rtrim($dir, '/') : '');
            $remote = SftpRemote::connect($this->connection());
            $result = $mode === 'switch'
                ? (new SwitchedReleasePublisher($remote))->publish($package)
                : (new InPlacePublisher($remote, (string) config('agentcms.static.sftp.public_dir')))
                    ->publish($package, (bool) $this->option('overwrite'), (bool) $this->option('confirm-public-dir'));
        } catch (PublishFailed|StaticExportFailed $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        } finally {
            fclose($lock);
        }

        $this->components->info("公開しました（版 {$result->version}・送信 {$result->sent}・変更なし {$result->unchanged}・削除 {$result->deleted}）");
        if ($result->warning !== null) {
            $this->components->warn($result->warning);
        }

        return self::SUCCESS;
    }

    private function connection(): SftpConnection
    {
        $keyPath = (string) config('agentcms.static.sftp.key_path');
        $real = $keyPath === '' ? false : realpath($keyPath); // 空の realpath は今いるフォルダになる

        // サイトのフォルダに置いた鍵は、commit や配布物に入り得る
        if ($real !== false && str_starts_with($real, (string) realpath(base_path()).DIRECTORY_SEPARATOR)) {
            throw new PublishFailed('SFTP の鍵はサイトのフォルダの外に置いてください');
        }

        return new SftpConnection(
            host: (string) config('agentcms.static.sftp.host'),
            port: (int) config('agentcms.static.sftp.port'),
            user: (string) config('agentcms.static.sftp.user'),
            keyPath: $keyPath,
            keyPassphrase: (string) config('agentcms.static.sftp.key_passphrase'),
            hostFingerprint: (string) config('agentcms.static.sftp.host_fingerprint'),
            root: (string) config('agentcms.static.sftp.root'),
            agentSocket: (string) config('agentcms.static.sftp.agent_socket'),
        );
    }
}
