<?php

declare(strict_types=1);

namespace AgentCms\Core\StaticPublish;

use phpseclib3\Crypt\Common\PrivateKey;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;
use phpseclib3\System\SSH\Agent;

/**
 * SFTP の公開先（phpseclib）。
 *
 * Laravel の SFTP ディスク（flysystem）を使わないのは、公開に要る 2 つの操作を持たないためである。
 * 参照先（symlink）の付け替えと、上書きの置き換え（`posix-rename@openssh.com`）。
 */
final class SftpRemote implements RemoteFiles
{
    /** SFTP の「種類」の番号で、参照先（symlink） */
    private const SYMLINK = 3;

    private function __construct(private readonly SFTP $sftp, private readonly string $root) {}

    public static function connect(SftpConnection $to, ?SFTP $sftp = null): self
    {
        $key = $to->agentSocket === ''
            ? self::loadKey($to)
            : self::attempt('ssh-agent への接続', static fn (): Agent => new Agent($to->agentSocket));
        $sftp ??= new SFTP($to->host, $to->port, $to->timeoutSeconds);
        $sftp->setTimeout($to->timeoutSeconds);
        $sftp->disableStatCache();

        // 鍵を使う前に、つないだ相手が本人かを確かめる
        $hostKey = self::attempt('接続', static fn (): mixed => $sftp->getServerPublicHostKey());
        $blob = is_string($hostKey) ? base64_decode(explode(' ', $hostKey)[1] ?? '', true) : false;
        $fingerprint = $blob === false ? '' : 'SHA256:'.rtrim(base64_encode(hash('sha256', $blob, true)), '=');

        if (! hash_equals($to->hostFingerprint, $fingerprint)) {
            throw new PublishFailed('接続先のホスト鍵が設定と違います。送信していません');
        }

        if (self::attempt('ログイン', static fn (): bool => $sftp->login($to->user, $key)) !== true) {
            throw new PublishFailed('SFTP にログインできませんでした');
        }

        return new self($sftp, rtrim($to->root, '/'));
    }

    public function read(string $path): ?string
    {
        $stat = $this->run("大きさの確認 {$path}", fn (): mixed => $this->sftp->stat($this->at($path)), missing: true);

        if ($stat === null) {
            return null;
        }

        $size = is_array($stat) && is_int($stat['size'] ?? null) ? $stat['size'] : throw new PublishFailed("大きさが分かりません: {$path}");
        // 長さを渡さない get() は、終わりの先まで読みに行き、余った返事を 1 つずつ上限まで待つ（時間切れにならない）
        $bytes = $this->run("読み取り {$path}", fn (): mixed => $this->sftp->get($this->at($path), false, 0, $size), missing: true);

        if (is_string($bytes) && strlen($bytes) !== $size) {
            throw new PublishFailed("最後まで読めませんでした: {$path}");
        }

        return is_string($bytes) ? $bytes : null;
    }

    public function write(string $path, string $bytes): void
    {
        $this->makeParent($path);
        $this->run("書き込み {$path}", fn (): bool => $this->sftp->put($this->at($path), $bytes));
    }

    public function replace(string $from, string $to): void
    {
        if (dirname($from) !== dirname($to)) {
            $this->makeParent($to);
        }

        $this->run("置き換え {$to}", fn (): bool => $this->sftp->posix_rename($this->at($from), $this->at($to)));
    }

    public function delete(string $path): void
    {
        $this->run("削除 {$path}", fn (): bool => $this->sftp->delete($this->at($path), false), missing: true);
    }

    public function link(string $target, string $link): void
    {
        $this->makeParent($link);
        $this->run("参照先の作成 {$link}", fn (): bool => $this->sftp->symlink($target, $this->at($link)));
    }

    public function readLink(string $link): ?string
    {
        $stat = $this->run("確認 {$link}", fn (): mixed => $this->sftp->lstat($this->at($link)), missing: true);

        if (! is_array($stat)) {
            return null;
        }

        if (($stat['type'] ?? self::SYMLINK) !== self::SYMLINK) {
            throw new PublishFailed("公開先の {$link} が、参照先（symlink）ではなく実物のフォルダかファイルです。この名前は公開の仕組みが使います。中身を確かめて別の名前に変えるか、別の root を指定してください");
        }

        $target = $this->run("参照先の確認 {$link}", fn (): mixed => $this->sftp->readlink($this->at($link)));

        return is_string($target) ? $target : throw new PublishFailed("{$link} の参照先を読めません");
    }

    public function names(string $dir): array
    {
        $names = $this->run("一覧 {$dir}", fn (): mixed => $this->sftp->nlist($this->at($dir)), missing: true);

        return is_array($names)
            ? array_values(array_filter($names, static fn (mixed $n): bool => is_string($n) && $n !== '.' && $n !== '..'))
            : [];
    }

    public function removeEmptyDir(string $dir): void
    {
        if ($this->names($dir) === []) {
            $this->run("フォルダの削除 {$dir}", fn (): bool => $this->sftp->rmdir($this->at($dir)), missing: true);
        }
    }

    private function makeParent(string $path): void
    {
        $dir = dirname($this->at($path));

        if (! is_array($this->run("確認 {$path}", fn (): mixed => $this->sftp->stat($dir), missing: true))) {
            $this->run("フォルダ作成 {$path}", fn (): bool => $this->sftp->mkdir($dir, 0755, true));
        }
    }

    private function at(string $path): string
    {
        return $this->root.'/'.$path;
    }

    /**
     * phpseclib は「無い」も「切れた」も false で返す。ここで分ける。
     *
     * @param  callable(): mixed  $operation
     */
    private function run(string $what, callable $operation, bool $missing = false): mixed
    {
        $result = self::attempt($what, $operation);

        if ($result !== false) {
            return $result;
        }

        if (! $this->sftp->isConnected()) {
            throw new PublishFailed("接続が切れました（{$what}）");
        }

        if ($missing && str_starts_with((string) $this->sftp->getLastSFTPError(), 'NET_SFTP_STATUS_NO_SUCH_FILE')) {
            return null;
        }

        throw new PublishFailed("公開先で断られました（{$what}）");
    }

    /** @param callable(): mixed $operation */
    private static function attempt(string $what, callable $operation): mixed
    {
        try {
            return $operation();
        } catch (\Throwable $e) {
            // 元の例外は**つながない**。引数（鍵・ファイルの中身）が trace からログへ出るため
            throw new PublishFailed("SFTP の処理に失敗しました（{$what}・".(new \ReflectionClass($e))->getShortName().'）');
        }
    }

    private static function loadKey(SftpConnection $to): PrivateKey
    {
        $contents = is_file($to->keyPath) ? file_get_contents($to->keyPath) : false;

        if ($contents === false) {
            throw new PublishFailed('SFTP の鍵ファイルを読めません（AGENTCMS_STATIC_SFTP_KEY_PATH）');
        }

        $key = self::attempt('鍵の読み込み', static fn (): mixed => $to->keyPassphrase === ''
            ? PublicKeyLoader::load($contents)
            : PublicKeyLoader::load($contents, $to->keyPassphrase));

        return $key instanceof PrivateKey ? $key : throw new PublishFailed('SFTP の鍵ファイルが秘密鍵ではありません');
    }
}
