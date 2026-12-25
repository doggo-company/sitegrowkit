<?php

/**
 * 合図のファイルに従って、**本物の TCP 接続を途中で切る**中継。
 *
 *   php proxy.php <待つポート> <中継先のポート> <合図のファイル> [中継先のホスト]
 *
 * 閉じるたびに、通した量を `<合図のファイル>.total` に「上り 下り」で書く。
 *
 * 合図: `up N` = クライアントから N byte 通したら切る / `down 0` = 次の返事を渡さずに切る /
 *       `hold N` = 返事を N byte 渡したら、**切らずに黙る**（つながったまま何も届かない）
 */
[, $listen, $target, $control] = $argv;
$host = $argv[4] ?? '127.0.0.1';
$server = stream_socket_server("tcp://127.0.0.1:{$listen}") ?: exit(1);
/** @var array<int, array{client: resource, upstream: resource, passed: int, up: int, down: int, held: bool}> $pairs */
$pairs = [];

while (true) {
    $read = [$server];
    foreach ($pairs as $pair) {
        // 黙っている間も、クライアントが閉じたことだけは見る
        array_push($read, $pair['client'], ...($pair['held'] ? [] : [$pair['upstream']]));
    }
    $none = null;
    if (! stream_select($read, $none, $none, 5)) {
        continue;
    }

    if (in_array($server, $read, true)) {
        $client = stream_socket_accept($server);
        $upstream = @stream_socket_client("tcp://{$host}:{$target}");
        if ($client && $upstream) {
            $pairs[] = ['client' => $client, 'upstream' => $upstream, 'passed' => 0, 'up' => 0, 'down' => 0, 'held' => false];
        }
    }

    foreach ($pairs as $i => $pair) {
        foreach (['up' => ['client', 'upstream'], 'down' => ['upstream', 'client']] as $way => [$from, $to]) {
            if (! in_array($pair[$from], $read, true)) {
                continue;
            }

            $data = fread($pair[$from], 65536);
            $cut = $data === '' || $data === false;
            $order = @file_get_contents($control);

            if (! $cut && is_string($order) && $order !== '') {
                [$orderWay, $limit] = explode(' ', $order);
                if ($orderWay === 'hold' && $way === 'down') {
                    $data = substr($data, 0, max(0, (int) $limit - $pairs[$i]['down']));
                    $pairs[$i]['held'] = $pairs[$i]['down'] + strlen($data) >= (int) $limit;
                }
                if ($orderWay === $way) {
                    $left = (int) $limit - $pairs[$i]['passed'];
                    $cut = strlen($data) > $left;
                    $data = substr($data, 0, max(0, $left));
                    $pairs[$i]['passed'] += strlen($data);
                }
            }

            $pairs[$i][$way] += strlen((string) $data);

            if ($pairs[$i]['held'] && $way === 'up') {
                $data = '';
            }

            for ($sent = 0; $sent < strlen((string) $data); $sent += $n) {
                $n = @fwrite($pair[$to], substr($data, $sent));
                if (! $n) {
                    $cut = true;
                    break;
                }
            }

            if ($cut) {
                file_put_contents($control.'.total', $pairs[$i]['up'].' '.$pairs[$i]['down']);
                fclose($pair['client']);
                fclose($pair['upstream']);
                unset($pairs[$i]);
                break;
            }
        }
    }
}
