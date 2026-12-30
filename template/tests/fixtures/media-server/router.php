<?php

declare(strict_types=1);

/**
 * 大きさの守りを**本物の curl で**当てるための応答（Phase 9.14 / キュー3）。
 *
 * `Http::fake()` は curl を通らない。**効くかどうかは、本物を通さないと分からない。**
 *
 * - `/small`            … 上限内の応答（**止めてはいけない**側）
 * - `/declared`         … `Content-Length` を宣言した巨大な応答
 * - `/declared-stalled` … 巨大だと宣言したまま、本文を送らずに待たせる
 * - `/understated`      … 小さく宣言して、大きく送る
 * - `/chunked`          … 宣言しない巨大な応答
 * - `/endless`          … 宣言せず、相手が切るまで送り続ける
 * - `/encoded`          … 圧縮した応答（解くと上限を超える）
 * - `/redirect`         … `/small` へ転送する
 *
 * 巨大といっても、こちらのディスクとメモリを使わないように**その場で作って流す**。
 */
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$chunk = str_repeat('x', 64 * 1024);
$chunks = 200; // 12.5 MB — 試験の上限（1 MB）より十分大きい

header('Content-Type: image/png');

if ($path === '/small') {
    echo str_repeat('x', 1024);

    return;
}

if ($path === '/redirect') {
    header('Location: /small', true, 302);

    return;
}

if ($path === '/encoded') {
    header('Content-Encoding: gzip');
    echo gzencode(str_repeat($chunk, $chunks));

    return;
}

if ($path === '/declared-stalled') {
    header('Content-Length: '.($chunks * strlen($chunk)));
    echo 'x';
    flush();
    sleep(30);

    return;
}

if ($path === '/endless') {
    // 相手が切ると PHP がここで終わる。守りが壊れていても溢れない速さ（毎秒およそ 6 MB）で送る
    while (true) {
        echo $chunk;
        flush();
        usleep(10_000);
    }
}

if ($path === '/understated') {
    header('Content-Length: 1024');
}

if ($path === '/declared') {
    header('Content-Length: '.($chunks * strlen($chunk)));
}

// chunked のときは Content-Length を出さない（PHP が chunked で返す）
for ($i = 0; $i < $chunks; $i++) {
    echo $chunk;
    flush();
}
