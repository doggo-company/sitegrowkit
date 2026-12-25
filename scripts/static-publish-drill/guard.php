<?php

/**
 * 公開先の他人の物・名前のぶつかり・黙った相手を、本物の SFTP で確かめる。起動は `run.sh`。
 *
 *   guard.php             … 全部。約束が破れていれば exit 1
 *   guard.php silent <名前> <ポート> … （内部用）中継ごしに 1 回送る。外から時間を測るために別プロセスにする
 */

declare(strict_types=1);

use AgentCms\Core\StaticExport\StaticExporter;
use AgentCms\Core\StaticExport\StaticPackage;
use AgentCms\Core\StaticPublish\InPlacePublisher;
use AgentCms\Core\StaticPublish\PublishFailed;
use AgentCms\Core\StaticPublish\SftpConnection;
use AgentCms\Core\StaticPublish\SftpRemote;
use AgentCms\Core\StaticPublish\SwitchedReleasePublisher;

require dirname(__DIR__, 2).'/template/vendor/autoload.php';
require __DIR__.'/SteppingRemote.php';

const SILENT_TIMEOUT = 3;

$work = (string) getenv('DRILL_WORK');

function connect(string $case, ?int $port = null, int $timeout = 30): SftpRemote
{
    return SftpRemote::connect(new SftpConnection(
        '127.0.0.1', $port ?? (int) getenv('DRILL_SFTP_PORT'), 'site',
        getenv('DRILL_WORK').'/id', '', (string) getenv('DRILL_FINGERPRINT'), '/srv/site/'.$case, timeoutSeconds: $timeout,
    ));
}

/** @param list<string> $pages */
function package(string $label, array $pages, string $server = ''): StaticPackage
{
    $in = getenv('DRILL_WORK')."/guard-in-{$label}";
    mkdir($in.'/pages', 0700, true);
    mkdir($in.'/public', 0700);
    file_put_contents($in.'/public/table.png', str_repeat($label, 100));
    foreach ($pages as $page) {
        file_put_contents("{$in}/pages/{$page}.html", "<html><b>{$label}</b><img src=\"/table.png\"></html>");
    }
    file_put_contents($in.'/input.json', json_encode([
        'format' => 'sitegrowkit.static-input/1', 'publicUrl' => 'https://www.example.com', 'renderedAt' => '2026-01-01T00:00:00+09:00',
        'internalOrigins' => [], 'assetRoots' => [['urlPrefix' => '/', 'dir' => $in.'/public']], 'server' => $server,
        'pages' => array_map(static fn (string $p): array => ['path' => "/{$p}", 'source' => "pages/{$p}.html"], $pages),
    ]));

    return (new StaticExporter)->export($in, getenv('DRILL_WORK')."/guard-out-{$label}");
}

/** @param Closure(): mixed $publish 断られたら理由を返す */
function refusal(Closure $publish): ?string
{
    try {
        $publish();

        return null;
    } catch (PublishFailed $e) {
        return $e->getMessage();
    }
}

if (($argv[1] ?? '') === 'silent') {
    $error = refusal(static fn () => (new SwitchedReleasePublisher(connect($argv[2], (int) $argv[3], SILENT_TIMEOUT)))
        ->publish(StaticPackage::open($work.'/guard-out-new')));
    echo $error ?? '成功';
    exit($error === null ? 0 : 1);
}

$bad = 0;
$check = static function (string $what, bool $ok, string $seen) use (&$bad): void {
    $bad += $ok ? 0 : 1;
    printf("%s %s … %s\n", $ok ? 'OK' : 'NG', $what, $seen);
};
$old = package('old', ['assets', 'guide', 'price'], 'xserver');
$new = package('new', ['assets', 'price'], 'xserver');
$third = package('third', ['assets', 'price'], 'xserver');

// 1. `assets` という名前のページ。付け替えの直前で止める
(new SwitchedReleasePublisher(connect('names')))->publish($old);
$stepping = null;
$stepping = new SteppingRemote(connect('names'), static function (int $n) use (&$stepping): void {
    $stepping->log[$n - 1]['name'] === 'replace current' && throw new PublishFailed('ここで切る');
});
refusal(static fn () => (new SwitchedReleasePublisher($stepping))->publish($new));
$seen = [];
foreach (['price', 'assets'] as $page) {
    $curl = curl_init('http://127.0.0.1:'.getenv('DRILL_HTTP_SWITCH')."/{$page}/");
    curl_setopt_array($curl, [CURLOPT_HTTPHEADER => ['Host: names.test'], CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 10]);
    $response = (string) curl_exec($curl);
    $html = preg_match('#<b>(\w+)</b>#', $response, $m) === 1 ? $m[1] : 'HTTP '.curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $seen[$page] = $html.' / '.(preg_match('#^cache-control: (.*?)\r?$#mi', $response, $m) === 1 ? $m[1] : 'cache-control なし');
}
$text = json_encode($seen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$check('assets という名前のページも、付け替えまで旧版のまま', count(preg_grep('#^old /#', $seen) ?: []) === 2, $text);
$check('どちらのページにも 1 年キャッシュを付けない', count(preg_grep('#/ no-cache$#', $seen) ?: []) === 2, $text);

// 2-1. switch: 名前の形が同じだけの、他人の物
$remote = connect('strangers');
$strangers = ['assets/'.str_repeat('a', 32).'.jpg', '_assets/'.str_repeat('a', 32).'.jpg', 'releases/'.str_repeat('b', 16).'/index.html'];
foreach ($strangers as $path) {
    $remote->write($path, '手で置いた物');
}
foreach ([$old, $new, $third] as $package) {
    $result = (new SwitchedReleasePublisher($remote))->publish($package);
}
$lost = array_values(array_filter($strangers, static fn (string $path): bool => $remote->read($path) !== '手で置いた物'));
$check('switch で 3 回公開しても、手で置いた物が残る', $lost === [], $lost === [] ? '3 個とも残った' : '消えた: '.implode(' ', $lost));

$releases = $remote->names('releases');
$check('自分の古い版は片付ける', $result->warning === null && $result->deleted === 1 && ! in_array($old->version, $releases, true) && count($releases) === 3, $result->warning ?? "削除 {$result->deleted} 版・残り ".count($releases).'（手で置いた 1 つを含む）');

// 2-2. in-place: public_dir を変えて送る
$remote = connect('moved');
(new InPlacePublisher($remote, 'public_html/test'))->publish($old);
$hand = ['public_html/price/index.html', 'public_html/guide/index.html'];
foreach ($hand as $path) {
    $remote->write($path, '手で置いた物');
}
$error = refusal(static fn () => (new InPlacePublisher($remote, 'public_html'))->publish($new));
$state = array_map(static fn (string $path): string => match ($remote->read($path)) {
    null => '消えた', '手で置いた物' => '残った', default => '上書きされた'
}, $hand);
$check('public_dir を変えたら、何も触らず止まる', $error !== null && $state === ['残った', '残った'], 'price='.$state[0].' guide='.$state[1].' / '.($error ?? '成功してしまった'));

// 3. つながったまま黙る相手。位置ごとに中継を立て、同時に流す
$limit = SILENT_TIMEOUT + 5.0; // つなぐ時間と、黙るまでに進む時間を足す
$runs = [];
foreach (range(3300, 10800, 500) as $i => $at) {
    $port = (int) getenv('DRILL_PROXY_PORT') + 10 + $i;
    (new SwitchedReleasePublisher(connect("silent-{$at}")))->publish($old);
    file_put_contents("{$work}/order-silent-{$at}", "hold {$at}");
    $proxy = proc_open([PHP_BINARY, __DIR__.'/proxy.php', (string) $port, (string) getenv('DRILL_SFTP_PORT'), "{$work}/order-silent-{$at}"], [], $none);
    $runs[$at] = ['proxy' => $proxy, 'port' => $port];
}
usleep(500_000);
foreach ($runs as $at => $run) {
    $child = proc_open([PHP_BINARY, __FILE__, 'silent', "silent-{$at}", (string) $run['port']], [1 => ['pipe', 'w']], $pipes);
    $runs[$at] += ['child' => $child, 'out' => $pipes[1], 'from' => microtime(true), 'seconds' => null];
}
do {
    usleep(50_000);
    $waiting = 0;
    foreach ($runs as $at => $run) {
        if ($run['seconds'] !== null) {
            continue;
        }
        $status = proc_get_status($run['child']);
        $seconds = microtime(true) - $run['from'];
        if ($status['running'] && $seconds < $limit) {
            $waiting++;

            continue;
        }
        $status['running'] && proc_terminate($run['child'], 9);
        $runs[$at]['seconds'] = $seconds;
        $said = $status['running'] ? '終わらないので止めた' : (string) stream_get_contents($run['out']);
        $check("下り {$at} byte で黙った相手を、時間切れで諦める", $status['exitcode'] === 1 && str_contains($said, 'TimeoutException'), sprintf('%.1f 秒・%s', $seconds, $said));
        proc_terminate($run['proxy']);
    }
} while ($waiting > 0);

echo $bad === 0 ? "守りの試験: 合格\n" : "守りの試験: 不合格 {$bad} 件\n";
exit($bad === 0 ? 0 : 1);
