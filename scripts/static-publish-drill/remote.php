<?php

/**
 * 実在のサーバーで、**公開コマンドそのもの**の通信を途中で切り、ふつうの URL で見える物を記録する。
 *
 *   php remote.php prepare <名前> <版の数> [xserver]  … 見本（架空・noindex）を、値段を変えて書き出す
 *   php remote.php cuts <名前> <方式> <回数> <間の秒>  … 1 本ずつ順に、切る → 見る → 送り直す → 見る
 *   php remote.php publish <名前> <方式> <番目>        … 切らずに 1 回送る（戻すときも同じ）
 *   php remote.php watch <名前> <方式> <番目> <秒>     … 送った後、ふつうの URL が揃うまでを見る
 *
 * 接続先は環境変数だけで受け取り、記録にも書かない:
 *   REMOTE_HOST REMOTE_PORT REMOTE_USER REMOTE_FINGERPRINT REMOTE_AGENT（ssh-agent の socket）
 *   REMOTE_ROOT（この下の <名前>/ だけを使う。**URL で開けない場所**） REMOTE_WORK（手元の作業場所）
 *   REMOTE_URL（公開側の URL。<REMOTE_URL>/<名前>/current と /public_html で見る）
 *     公開側の <名前>/ には、REMOTE_ROOT/<名前>/current（in-place は public_html）への symlink だけを先に置く
 */

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\StaticSampleSite;

$template = dirname(__DIR__, 2).'/template';
$autoload = require $template.'/vendor/autoload.php';
$autoload->addPsr4('Tests\\', $template.'/tests/');

const PUBLIC_DIRS = ['switch' => 'current', 'in-place' => 'public_html'];

function env_(string $name): string
{
    return getenv($name) ?: exit("{$name} がありません\n");
}

function yen(int $i): string
{
    return number_format(200_000 + $i * 1_000).'円';
}

function base(string $name, string $mode): string
{
    return env_('REMOTE_URL')."/{$name}/".PUBLIC_DIRS[$mode];
}

/** @return array{int, string} */
function http(string $url): array
{
    static $curl = null;
    $curl ??= curl_init();
    curl_setopt_array($curl, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
    $body = curl_exec($curl);

    return [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), is_string($body) ? $body : ''];
}

/**
 * 全ページと、そのページが指す画像・CSS・JS を取る。
 *
 * @return array{state: string, broken: list<string>, prices: array<string, string>, assets: list<string>}
 */
function look(string $name, string $mode, bool $bypassCache = false): array
{
    $query = $bypassCache ? '?x='.bin2hex(random_bytes(6)) : '';
    [$broken, $prices, $assets] = [[], [], []];

    foreach (array_keys(StaticSampleSite::PAGES) as $page) {
        [$status, $html] = http(base($name, $mode)."/{$page}/{$query}");

        if ($status !== 200 || ! str_ends_with(rtrim($html), '</html>') || preg_match('/2\d\d,000円/', $html, $m) !== 1 || ! str_contains($html, 'content="noindex')) {
            $broken[] = "/{$page}/ ({$status})";

            continue;
        }
        $prices[$page] = $m[0];
        preg_match_all('#/_assets/[0-9a-f]{32}\.\w+#', $html, $found);
        count($found[0]) >= 3 || $broken[] = "/{$page}/ の参照が少なすぎる";
        array_push($assets, ...$found[0]);
    }

    $assets = array_values(array_unique($assets));
    array_push($broken, ...missing($name, $mode, $assets, $query));
    $seen = array_values(array_unique($prices));

    return ['state' => $broken !== [] ? 'broken' : (count($seen) === 1 ? $seen[0] : 'mixed'), 'broken' => $broken, 'prices' => $prices, 'assets' => $assets];
}

/**
 * @param  list<string>  $assets
 * @return list<string> 開かない物
 */
function missing(string $name, string $mode, array $assets, string $query = ''): array
{
    $missing = [];
    foreach ($assets as $path) {
        [$status, $bytes] = http(base($name, $mode).$path.$query);
        if ($status !== 200 || ! str_starts_with(hash('sha256', $bytes), substr($path, 9, 32))) {
            $missing[] = "{$path} ({$status})";
        }
    }

    return $missing;
}

/** 利用者と同じ入口。別プロセスで artisan を動かす。@return array{code: int, output: string, seconds: float} */
function publish(string $name, string $mode, int $version, string $host, string $port): array
{
    $started = microtime(true);
    $process = proc_open(
        [PHP_BINARY, dirname(__DIR__, 2).'/template/artisan', 'agentcms:static-publish', trim((string) file_get_contents(env_('REMOTE_WORK')."/{$name}/{$version}")), "--mode={$mode}", '--no-ansi'],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, [
            ...getenv(), 'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'LOG_CHANNEL' => 'null', 'CACHE_STORE' => 'array',
            'AGENTCMS_STATIC_SFTP_HOST' => $host, 'AGENTCMS_STATIC_SFTP_PORT' => $port, 'AGENTCMS_STATIC_SFTP_USER' => env_('REMOTE_USER'),
            'AGENTCMS_STATIC_SFTP_KEY_PATH' => '', 'AGENTCMS_STATIC_SFTP_AGENT_SOCKET' => env_('REMOTE_AGENT'),
            'AGENTCMS_STATIC_SFTP_HOST_FINGERPRINT' => env_('REMOTE_FINGERPRINT'),
            'AGENTCMS_STATIC_SFTP_ROOT' => env_('REMOTE_ROOT').'/'.$name, 'AGENTCMS_STATIC_SFTP_PUBLIC_DIR' => PUBLIC_DIRS['in-place'],
        ],
    );
    $output = trim((string) stream_get_contents($pipes[1]));

    return ['code' => proc_close($process), 'output' => (string) preg_replace('/\s+/', ' ', $output), 'seconds' => round(microtime(true) - $started, 1)];
}

$command = $argv[1] ?? '';
$name = $argv[2] ?? '';
preg_match('/\A[a-z0-9]+\z/', $name) === 1 || exit("使い方はファイルの先頭\n");
$work = env_('REMOTE_WORK').'/'.$name;

if ($command === 'prepare') {
    $versions = (int) $argv[3];
    foreach (['framework/views', 'framework/cache/data', 'framework/sessions', 'app/public', 'logs'] as $dir) {
        mkdir("{$work}/storage/{$dir}", 0700, true);
    }
    touch($work.'/db.sqlite');
    foreach (['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)), 'APP_URL' => 'http://cms-host.internal:8180',
        'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $work.'/db.sqlite', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'LOG_CHANNEL' => 'null'] as $key => $value) {
        putenv("{$key}={$value}");
        $_ENV[$key] = $_SERVER[$key] = $value;
    }
    $app = require $template.'/bootstrap/app.php';
    $app->useStoragePath($work.'/storage');
    $app->make(Kernel::class)->bootstrap();
    Artisan::call('migrate', ['--force' => true]);
    $site = new StaticSampleSite;

    for ($i = 0; $i < $versions; $i++) {
        foreach (array_keys(StaticSampleSite::PAGES) as $slug) {
            $i === 0 ? $site->create($slug, yen($i)) : $site->draftPrice($slug, yen($i));
            $site->publish($slug);
        }
        $code = Artisan::call('agentcms:static-export', [
            '--page' => array_keys(StaticSampleSite::PAGES), '--public-url' => base($name, $argv[5] ?? 'switch'),
            '--server' => ($argv[4] ?? '') === 'xserver' ? 'xserver' : '', '--out' => "{$work}/export-{$i}",
        ]);
        $code === 0 || exit('書き出しに失敗: '.Artisan::output());
        file_put_contents("{$work}/{$i}", (glob("{$work}/export-{$i}/*") ?: [''])[0]);
    }
    echo "{$name}: {$versions} 版\n";
    exit(0);
}

$mode = $argv[3] ?? '';
isset(PUBLIC_DIRS[$mode]) || exit("方式は switch か in-place\n");
$direct = static fn (int $version): array => publish($name, $mode, $version, env_('REMOTE_HOST'), env_('REMOTE_PORT'));

if ($command === 'publish') {
    $result = $direct((int) $argv[4]);
    echo json_encode([...$result, 'state' => look($name, $mode)['state'], 'actual' => look($name, $mode, true)['state']], JSON_UNESCAPED_UNICODE), "\n";
    exit($result['code']);
}

if ($command === 'watch') {
    [$version, $limit] = [(int) $argv[4], (int) $argv[5]];
    // 前にためられた分（60 秒）が切れるのを待ち、ページごとに時刻をずらして開く（訪問者がばらばらに来た状態）
    sleep(65);
    foreach (array_keys(StaticSampleSite::PAGES) as $page) {
        http(base($name, $mode)."/{$page}/");
        sleep(15);
    }
    $before = look($name, $mode);
    $result = $direct($version);
    $started = microtime(true);
    $rows = [];
    do {
        $now = look($name, $mode);
        $rows[] = ['at' => round(microtime(true) - $started), 'state' => $now['state'], 'prices' => $now['prices'], 'broken' => $now['broken']];
        $settled = $now['state'] === yen($version);
        $settled || sleep(5);
    } while (! $settled && microtime(true) - $started < $limit);
    echo json_encode(['before' => $before['state'], 'publish' => $result, 'actual' => look($name, $mode, true)['state'], 'old_assets_missing' => missing($name, $mode, $before['assets'], '?x='.bin2hex(random_bytes(6))), 'rows' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit($settled ? 0 : 1);
}

$command === 'cuts' || exit("使い方はファイルの先頭\n");
[$count, $gap] = [(int) $argv[4], (int) $argv[5]];
$control = $work.'/order';
$port = (string) (getenv('DRILL_PROXY_PORT') ?: 42730);
@unlink($control);
$proxy = proc_open([PHP_BINARY, __DIR__.'/proxy.php', $port, env_('REMOTE_PORT'), $control, env_('REMOTE_HOST')], [], $pipes);
register_shutdown_function(static fn () => proc_terminate($proxy));
sleep(1);
$via = static fn (int $version): array => publish($name, $mode, $version, '127.0.0.1', $port);

$first = $via(0);
$first['code'] === 0 || exit("最初の公開に失敗: {$first['output']}\n");
$whole = $via(1);
$whole['code'] === 0 || exit("2 回目の公開に失敗: {$whole['output']}\n");
[$up, $down] = array_map(intval(...), explode(' ', (string) file_get_contents($control.'.total')));
printf("切らない公開: %.1f 秒・上り %d byte・下り %d byte\n", $whole['seconds'], $up, $down);
$log = fopen($work.'/cuts.jsonl', 'w');
$tally = [];

for ($i = 0; $i < $count; $i++) {
    // 3 回に 1 回は返事の側で切る。場所は、結果が変わり得る所（switch は付け替えと片付け、in-place は HTML）に厚くする
    $way = $i % 3 === 2 ? 'down' : 'up';
    $total = $way === 'up' ? $up : $down;
    $u = ($i + 0.5) / $count;
    $place = 0.0;
    foreach ($mode === 'switch' ? [[0.5, 0.05, 0.9], [0.5, 0.9, 0.998]] : [[0.25, 0.05, 0.55], [0.6, 0.55, 0.95], [0.15, 0.95, 0.998]] as [$share, $from, $to]) {
        if ($u <= $share) {
            $place = $from + ($to - $from) * $u / $share;
            break;
        }
        $u -= $share;
    }
    $at = (int) ($total * $place);
    [$old, $new] = [$i + 1, $i + 2];
    $before = look($name, $mode);
    file_put_contents($control, "{$way} {$at}");
    $cut = $via($new);
    @unlink($control);
    sleep(1); // 届いた最後の操作を、サーバーが済ませるのを待つ
    $after = look($name, $mode);
    $actual = look($name, $mode, true);
    $retry = $via($new);
    $final = look($name, $mode);
    $label = static fn (string $state): string => [yen($old) => 'old', yen($new) => 'new'][$state] ?? $state;
    $row = [
        'i' => $i, 'order' => "{$way} {$at}/{$total}", 'before' => $label($before['state']), 'code' => $cut['code'], 'output' => $cut['output'],
        'after' => $label($after['state']), 'actual' => $label($actual['state']), 'broken' => [...$after['broken'], ...$actual['broken']], 'prices' => $after['prices'],
        'retry' => $retry['code'], 'final' => $label($final['state']), 'final_broken' => $final['broken'], 'retry_seconds' => $retry['seconds'],
        // 送る前にページを開いた人が、後から画像・CSS を取りに来る
        'old_assets_missing' => missing($name, $mode, $before['assets'], '?x='.bin2hex(random_bytes(6))),
    ];
    fwrite($log, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
    foreach (['cut' => $cut['code'] !== 0 ? 'yes' : 'no', 'after' => $row['after'], 'actual' => $row['actual'], 'final' => $row['final'], 'old_assets' => $row['old_assets_missing'] === [] ? 'ok' : 'missing'] as $key => $value) {
        $tally[$key][$value] = ($tally[$key][$value] ?? 0) + 1;
    }
    printf("%d %s 切断=%s 直後=%s(実物 %s) 送り直し=%s 前の画像の欠け=%d %s\n", $i, $row['order'], $cut['code'], $row['after'], $row['actual'], $row['final'], count($row['old_assets_missing']), $cut['output']);
    sleep($gap);
}
echo json_encode(['mode' => $mode, 'count' => $count, ...$tally], JSON_UNESCAPED_UNICODE), "\n";
