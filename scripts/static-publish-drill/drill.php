<?php

/**
 * 送信を途中で切り、その時点の公開側を HTTP で取って記録する。起動は `run.sh`。
 *
 *   prepare … 見本サイトを作り、公開コマンドで旧版・新版を書き出す
 *   plan    … 切らずに 1 回送り、各操作の直前の公開側を記録して、切る場所の一覧を作る
 *   cut i n … 一覧の i 番目（n おき）を実際に切る
 *   report  … 集計。約束が破れていれば exit 1
 */

declare(strict_types=1);

use AgentCms\Core\StaticExport\StaticPackage;
use AgentCms\Core\StaticPublish\InPlacePublisher;
use AgentCms\Core\StaticPublish\PublishFailed;
use AgentCms\Core\StaticPublish\RemoteFiles;
use AgentCms\Core\StaticPublish\SftpConnection;
use AgentCms\Core\StaticPublish\SftpRemote;
use AgentCms\Core\StaticPublish\SwitchedReleasePublisher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\StaticSampleSite;

$template = dirname(__DIR__, 2).'/template';
$autoload = require $template.'/vendor/autoload.php';
require __DIR__.'/SteppingRemote.php';

const OLD = '298,000円';
const NEW_PRICE = '312,000円';
const HIDDEN = ['399,000円', '455,000円'];
const MODES = ['switch' => 'current', 'in-place' => 'public_html'];

$work = (string) getenv('DRILL_WORK');
$modes = array_intersect(array_keys(MODES), explode(',', (string) (getenv('DRILL_MODES') ?: 'switch,in-place')));

function publish(string $mode, RemoteFiles $remote, StaticPackage $package): void
{
    $mode === 'switch'
        ? (new SwitchedReleasePublisher($remote))->publish($package)
        : (new InPlacePublisher($remote, MODES['in-place']))->publish($package);
}

function connect(string $case, ?int $port = null): SftpRemote
{
    return SftpRemote::connect(new SftpConnection(
        '127.0.0.1', $port ?? (int) getenv('DRILL_SFTP_PORT'), 'site',
        getenv('DRILL_WORK').'/id', '', (string) getenv('DRILL_FINGERPRINT'), '/srv/site/'.$case,
    ));
}

/** @return array{int, string} */
function http(string $mode, string $case, string $path): array
{
    static $curl = null;
    $curl ??= curl_init();
    $port = getenv($mode === 'switch' ? 'DRILL_HTTP_SWITCH' : 'DRILL_HTTP_INPLACE');
    curl_setopt_array($curl, [
        CURLOPT_URL => "http://127.0.0.1:{$port}{$path}", CURLOPT_HTTPHEADER => ["Host: {$case}.test"],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
    ]);
    $body = curl_exec($curl);

    return [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), is_string($body) ? $body : ''];
}

/**
 * 訪問者として全ページと、そのページが指す画像・CSS・JS を取る。
 *
 * @return array{state: string, broken: list<string>, prices: array<string, string>, requests: int}
 */
function look(string $mode, string $case): array
{
    $broken = [];
    $prices = [];
    $requests = 0;

    foreach (array_keys(StaticSampleSite::PAGES) as $page) {
        [$status, $html] = http($mode, $case, "/{$page}/");
        $requests++;
        $has = array_keys(array_filter(['old' => str_contains($html, OLD), 'new' => str_contains($html, NEW_PRICE)]));

        if ($status !== 200 || ! str_ends_with(rtrim($html), '</html>') || count($has) !== 1) {
            $broken[] = "/{$page}/ ({$status})";

            continue;
        }
        $prices[$page] = $has[0];

        preg_match_all('#/_assets/([0-9a-f]{32})\.\w+#', $html, $assets, PREG_SET_ORDER);
        if (count($assets) < 3) {
            $broken[] = "/{$page}/ の参照が少なすぎる";
        }
        foreach ($assets as [$path, $hash]) {
            [$status, $bytes] = http($mode, $case, $path);
            $requests++;
            if ($status !== 200 || ! str_starts_with(hash('sha256', $bytes), $hash)) {
                $broken[] = "/{$page}/ の {$path} ({$status})";
            }
        }
    }

    $seen = array_values(array_unique($prices));

    return ['state' => $broken !== [] ? 'broken' : (count($seen) === 1 ? $seen[0] : 'mixed'), 'broken' => $broken, 'prices' => $prices, 'requests' => $requests];
}

/** @return array<string, StaticPackage> */
function packages(string $work): array
{
    return ['old' => StaticPackage::open((string) file_get_contents($work.'/old')), 'new' => StaticPackage::open((string) file_get_contents($work.'/new'))];
}

$command = $argv[1] ?? '';

if ($command === 'prepare') {
    $autoload->addPsr4('Tests\\', $template.'/tests/');
    touch($work.'/db.sqlite');
    $app = require $template.'/bootstrap/app.php';
    $app->useStoragePath($work.'/storage');
    foreach (['framework/views', 'framework/cache/data', 'framework/sessions', 'app/public', 'logs'] as $dir) {
        mkdir($work.'/storage/'.$dir, 0700, true);
    }
    $app->make(Kernel::class)->bootstrap();
    Artisan::call('migrate', ['--force' => true]);

    $site = new StaticSampleSite;
    $export = static function (string $name) use ($work): void {
        $code = Artisan::call('agentcms:static-export', [
            '--page' => array_keys(StaticSampleSite::PAGES), '--public-url' => 'https://www.example.com', '--out' => "{$work}/export-{$name}",
        ]);
        $code === 0 || exit('書き出しに失敗: '.Artisan::output());
        file_put_contents("{$work}/{$name}", (glob("{$work}/export-{$name}/*") ?: [''])[0]);
    };
    foreach (array_keys(StaticSampleSite::PAGES) as $slug) {
        $site->create($slug, OLD);
        $site->publish($slug);
    }
    $export('old');
    foreach (array_keys(StaticSampleSite::PAGES) as $slug) {
        $site->draftPrice($slug, NEW_PRICE);
        $site->publish($slug);
    }
    // 出てはいけない物: 公開済みページの下書きと、予約前のページ
    $site->draftPrice('price', HIDDEN[0]);
    $site->create('next-term', HIDDEN[1]);
    $site->publish('next-term', now()->addDay()->toIso8601String());
    $export('new');

    // 書き出しの検査とは別に、出力の全 byte を探す
    $forbidden = [
        '下書き' => HIDDEN[0], '予約前' => HIDDEN[1], '親機の住所' => 'cms-host.internal', 'APP_KEY' => (string) config('app.key'),
        '作業フォルダ' => $work, 'サイトのフォルダ' => $template,
        '送信の鍵' => explode("\n", (string) file_get_contents($work.'/id'))[1],
    ];
    $files = 0;
    $hits = [];
    foreach (packages($work) as $package) {
        foreach ([...$package->contents(), 'manifest.json' => (string) file_get_contents($package->dir.'/manifest.json')] as $path => $bytes) {
            $files++;
            foreach ($forbidden as $label => $value) {
                $value !== '' || exit("検査する値が空: {$label}\n");
                str_contains($bytes, $value) && $hits[] = "{$label}: {$path}";
            }
        }
    }
    // 0 件が「探せていない」からではないこと: 公開中の金額は同じ探し方で見つかる
    str_contains(implode('', packages($work)['new']->contents()), NEW_PRICE) || exit("公開中の金額が見つからない\n");
    file_put_contents($work.'/leaks.json', json_encode(['files' => $files, 'kinds' => array_keys($forbidden), 'hits' => $hits], JSON_UNESCAPED_UNICODE));
    // 利用者と同じ入口（artisan）で、本物の SFTP へ送る。鍵と接続先の利用者名を画面に出さないことも見る
    $send = static function (string $mode, string $fingerprint) use ($work): array {
        config()->set('agentcms.static.sftp', [
            'host' => '127.0.0.1', 'port' => (int) getenv('DRILL_SFTP_PORT'), 'user' => 'site', 'key_path' => $work.'/id',
            'key_passphrase' => '', 'host_fingerprint' => $fingerprint, 'root' => "/srv/site/command-{$mode}", 'public_dir' => MODES[$mode],
        ]);

        return [Artisan::call('agentcms:static-publish', ['dir' => file_get_contents($work.'/new'), '--mode' => $mode]), Artisan::output()];
    };
    foreach (array_keys(MODES) as $mode) {
        [$refused] = $send($mode, 'SHA256:'.str_repeat('A', 43));
        $refused === 1 || exit("違うホスト鍵の相手へ送った\n");
        [$code, $output] = $send($mode, (string) getenv('DRILL_FINGERPRINT'));
        $state = look($mode, "command-{$mode}")['state'];
        ($code === 0 && $state === 'new' && ! str_contains($output, $forbidden['送信の鍵'])) || exit("公開コマンドが失敗: {$mode} {$code} {$state} {$output}\n");
    }
    echo "公開コマンド: 2 方式とも成功・違うホスト鍵は拒否\n";
    printf("書き出し: 旧 %d・新 %d ファイル\n", count(packages($work)['old']->files), count(packages($work)['new']->files));
    exit(0);
}

$packages = packages($work);

if ($command === 'plan') {
    $cuts = [];
    $timeline = [];

    foreach ($modes as $mode) {
        publish($mode, connect("base-{$mode}"), $packages['old']);
        publish($mode, connect("whole-{$mode}"), $packages['old']);
        $remote = null;
        $remote = new SteppingRemote(connect("whole-{$mode}"), function (int $n) use (&$remote, &$timeline, $mode): void {
            $timeline[$mode][] = ['before' => $remote->log[$n - 1]['name'], ...look($mode, "whole-{$mode}")];
        });
        publish($mode, $remote, $packages['new']);
        $timeline[$mode][] = ['before' => '（完了）', ...look($mode, "whole-{$mode}")];

        foreach ($remote->log as $i => ['name' => $name, 'bytes' => $bytes]) {
            $orders = ['届く前' => 'up 0', '返事の前' => 'down 0'] + ($bytes > 0 ? ['書きかけ' => 'up '.max(200, intdiv($bytes, 2))] : []);
            foreach ($orders as $how => $order) {
                $cuts[] = ['mode' => $mode, 'case' => 'c'.count($cuts), 'at' => $i + 1, 'operation' => $name, 'how' => $how, 'order' => $order];
            }
        }
    }

    file_put_contents($work.'/timeline.json', json_encode($timeline, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    file_put_contents($work.'/cuts.json', json_encode($cuts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    // 旧版を公開した状態を、切る回数だけ複製する（中身は run.sh がコンテナの中で実行）
    file_put_contents($work.'/cases', implode('', array_map(static fn (array $c): string => "base-{$c['mode']} {$c['case']}\n", $cuts)));
    printf("切る場所: %d\n", count($cuts));
    exit(0);
}

if ($command === 'cut') {
    [$worker, $workers] = [(int) $argv[2], (int) $argv[3]];
    $control = "{$work}/order-{$worker}";
    $port = (int) getenv('DRILL_PROXY_PORT') + $worker;
    $proxy = proc_open([PHP_BINARY, __DIR__.'/proxy.php', (string) $port, (string) getenv('DRILL_SFTP_PORT'), $control], [], $pipes);
    $results = [];

    try {
        for ($wait = 0; $wait < 50 && ! @fsockopen('127.0.0.1', $port); $wait++) {
            usleep(100_000);
        }

        foreach (json_decode((string) file_get_contents($work.'/cuts.json'), true) as $i => $cut) {
            if ($i % $workers !== $worker) {
                continue;
            }

            @unlink($control);
            $remote = new SteppingRemote(connect($cut['case'], $port), static function (int $n) use ($cut, $control): void {
                $n === $cut['at'] && file_put_contents($control, $cut['order']);
            });
            $error = null;
            try {
                publish($cut['mode'], $remote, $packages['new']);
            } catch (PublishFailed $e) {
                $error = $e->getMessage();
            }
            $wasCut = $remote->count === $cut['at'];
            usleep(50_000); // 届いた最後の操作を、サーバーが済ませるのを待つ
            $after = look($cut['mode'], $cut['case']);

            @unlink($control);
            try {
                publish($cut['mode'], connect($cut['case'], $port), $packages['new']); // もう一度送る
                $retry = look($cut['mode'], $cut['case'])['state'];
            } catch (PublishFailed $e) {
                $retry = $e->getMessage();
            }
            $results[] = [...$cut, 'cut' => $wasCut, 'error' => $error, 'after' => $after, 'retry' => $retry];
        }
    } finally {
        proc_terminate($proxy);
    }

    file_put_contents("{$work}/result-{$worker}.json", json_encode($results, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    exit(0);
}

if ($command === 'report') {
    $results = array_merge(...array_map(static fn (string $f): array => json_decode((string) file_get_contents($f), true), glob($work.'/result-*.json') ?: []));
    $timeline = json_decode((string) file_get_contents($work.'/timeline.json'), true);
    $leaks = json_decode((string) file_get_contents($work.'/leaks.json'), true);
    $planned = count(json_decode((string) file_get_contents($work.'/cuts.json'), true));
    $bad = [];
    count($results) === $planned || $bad[] = '流れていない切断がある: '.count($results)."/{$planned}";

    printf("漏れの検査: %d ファイル × %d 種 → %d 件\n", $leaks['files'], count($leaks['kinds']), count($leaks['hits']));
    $leaks['hits'] === [] || $bad[] = '漏れ: '.implode(' / ', $leaks['hits']);

    foreach ($modes as $mode) {
        $rows = array_values(array_filter($results, static fn (array $r): bool => $r['mode'] === $mode));
        $count = static fn (array $list, string $state): int => count(array_filter($list, static fn (array $r): bool => ($r['after'] ?? $r)['state'] === $state));
        $requests = array_sum(array_map(static fn (array $r): int => $r['after']['requests'], $rows)) + array_sum(array_column($timeline[$mode], 'requests'));

        printf("\n[%s] 送信中の各操作の直前: %d 時点 → 旧 %d・新 %d・混在 %d・欠け %d\n", $mode, count($timeline[$mode]), ...array_map(static fn (string $s): int => $count($timeline[$mode], $s), ['old', 'new', 'mixed', 'broken']));
        printf("[%s] 切断: %d 回（うち途中で止まった %d）→ 旧 %d・新 %d・混在 %d・欠け %d / 送り直し後に全部新 %d / HTTP %d 件\n", $mode, count($rows), count(array_filter($rows, static fn (array $r): bool => $r['cut'])), $count($rows, 'old'), $count($rows, 'new'), $count($rows, 'mixed'), $count($rows, 'broken'), count(array_filter($rows, static fn (array $r): bool => $r['retry'] === 'new')), $requests);

        foreach ($rows as $row) {
            $where = "{$mode} #{$row['at']} {$row['operation']}（{$row['how']}）";
            $row['cut'] || $bad[] = "切れていない: {$where}";
            $row['retry'] === 'new' || $bad[] = "送り直しても揃わない: {$where}";
            $row['after']['state'] !== 'broken' || $bad[] = "開かない: {$where} ".implode(', ', $row['after']['broken']);
            if ($row['after']['state'] === 'mixed') {
                $mode === 'switch' && $bad[] = "混在: {$where}";
                $mixed[$row['operation']] = true;
            }
        }
        foreach ($timeline[$mode] as $point) {
            $point['state'] !== 'broken' || $bad[] = "送信中に開かない: {$mode} {$point['before']} ".implode(', ', $point['broken']);
            $mode === 'switch' && $point['state'] === 'mixed' && $bad[] = "送信中に混在: {$point['before']}";
        }
    }

    if (isset($mixed)) {
        echo "\n混在が見えた切断の位置:\n  ".implode("\n  ", array_keys($mixed))."\n";
    }
    echo $bad === [] ? "\n合格\n" : "\n不合格 ".count($bad)." 件\n  ".implode("\n  ", array_slice($bad, 0, 15))."\n";
    exit($bad === [] ? 0 : 1);
}

exit("使い方: run.sh\n");
