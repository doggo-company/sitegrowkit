<?php

declare(strict_types=1);

namespace Tests\Feature\Wxr;

use AgentCms\Core\Wxr\Media\AddressGuard;
use AgentCms\Core\Wxr\Media\FetchedFile;
use AgentCms\Core\Wxr\Media\HostResolver;
use AgentCms\Core\Wxr\Media\MediaFailure;
use AgentCms\Core\Wxr\Media\RemoteFile;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * 大きさの守りが**本物の curl で効く**こと（Phase 9.14 / SPEC §C.6）。
 *
 * ## なぜ別の試験が要るのか
 *
 * `Http::fake()` は curl を通らない。繋ぎ方の指定が**受け付けられるかどうか**も、
 * 進捗 callback が呼ばれるかどうかも、本物を通さないと分からない。
 * 実際に、指定が 1 つ拒否されて**画像が 1 件も取れない**状態が、試験は緑のまま残っていた。
 *
 * ## `fetch()` を通す（**2 つの半分を出会わせる**）
 *
 * 最初はここで `options()` だけを本物の curl へ当て、`fetch()` は通していなかった。
 * その結果、**「curl が止まること」と「利用者に何が返るか」が別々の試験に分かれ**、
 * その隙間に「上限超過が `TooLarge` にならない」が丸ごと入っていた（F-21）。
 * fake 側は例外を通らないので `filesize` の再検査で `TooLarge` に届き、
 * 本物側は `MediaFailure` を見ていなかった。**どちらの半分も緑だった。**
 *
 * だから `fetch()` を通す。`AddressGuard` が `127.0.0.1` を塞ぐ壁は、
 * **`HostResolver` と同じ constructor 注入の seam** で越える
 * （`allowPrivate` は既定 `false` のまま・`final` も保つ）。
 *
 * ## いつも走る
 *
 * 以前は `WXR_MEDIA_LIMIT=1` を付けたときだけ走る試験で、壊れても誰も気づかなかった。
 * 繋ぐ先は自分で立てる `127.0.0.1` のサーバーだけで、外のサイトへは出ない。
 * ポートは OS に空きを選ばせる。
 */
final class RemoteFileLimitTest extends TestCase
{
    /** 1 MB。fixture は 12.5 MB を流してくる */
    private const MAX_BYTES = 1024 * 1024;

    /** 途中で止めれば 1 秒もかからない。`fetch()` の時間切れ（20 秒）とは区別できる長さ */
    private const PROMPT_SECONDS = 8;

    private ?Process $server = null;

    private int $port = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->port = $this->freePort();

        $this->server = new Process([
            PHP_BINARY, '-S', '127.0.0.1:'.$this->port,
            base_path('tests/fixtures/media-server/router.php'),
        ]);

        $this->server->start();
        $this->waitForServer();
    }

    protected function tearDown(): void
    {
        $this->server?->stop();

        parent::tearDown();
    }

    /**
     * `Content-Length` を宣言してくる相手は、**落とす前に**切れる。
     *
     * そして利用者には**「大きすぎた」と伝わる**。ここが `Fetch`（取れなかった）に
     * 落ちていたのが F-21 である。
     */
    public function test_宣言のある巨大な応答は落とす前に切れる(): void
    {
        [$file, $failure] = $this->fetchThrough('declared');

        $this->assertNull($file);
        $this->assertSame(MediaFailure::TooLarge, $failure, '大きすぎたことが伝わっていません');
    }

    /**
     * **大きさを宣言してこない相手も止まる。**
     *
     * ただし `fetch()` は最後にディスク上の大きさも見るので、この試験だけでは
     * 「途中で止めた」と「全部落としてから断った」を区別できない。
     * 区別するのは、終わらない応答を使う下の 2 本である。
     */
    public function test_宣言のない巨大な応答も途中で切れる(): void
    {
        [$file, $failure] = $this->fetchThrough('chunked');

        $this->assertNull($file);
        $this->assertSame(MediaFailure::TooLarge, $failure, '大きすぎたことが伝わっていません');
    }

    /** **全部を待たない。** 終わらない応答でも、上限を超えたところで切れる */
    public function test_終わらない応答は上限で切れる(): void
    {
        $started = microtime(true);
        [$file, $failure] = $this->fetchThrough('endless');

        $this->assertNull($file);
        $this->assertSame(MediaFailure::TooLarge, $failure);
        $this->assertLessThan(self::PROMPT_SECONDS, microtime(true) - $started, '途中で止めていません');
    }

    /** 宣言が上限を超えていれば、**本文が来るのを待たない** */
    public function test_宣言が大きければ本文を待たずに切れる(): void
    {
        $started = microtime(true);
        [$file, $failure] = $this->fetchThrough('declared-stalled');

        $this->assertNull($file);
        $this->assertSame(MediaFailure::TooLarge, $failure);
        $this->assertLessThan(self::PROMPT_SECONDS, microtime(true) - $started, '宣言を見て止めていません');
    }

    /** **宣言が嘘でも上限を超えない。** 小さく宣言して大きく送ってきても、置くのは宣言の分まで */
    public function test_宣言より多く送られても上限を超えない(): void
    {
        [$file, $failure] = $this->fetchThrough('understated');

        $this->assertNull($failure);
        $this->assertNotNull($file);
        $this->assertSame(1024, filesize($file->path));

        $file->discard();
    }

    /** 圧縮された応答を**ディスクの上で膨らませない** */
    public function test_圧縮された応答は解かずに置く(): void
    {
        [$file, $failure] = $this->fetchThrough('encoded');

        $this->assertNull($failure);
        $this->assertNotNull($file);
        $this->assertLessThan(self::MAX_BYTES, filesize($file->path));
        $this->assertStringStartsWith("\x1f\x8b", (string) file_get_contents($file->path));

        $file->discard();
    }

    /** 本物の応答でも**転送先を追わない** */
    public function test_転送の応答は追わない(): void
    {
        [$file, $failure] = $this->fetchThrough('redirect');

        $this->assertNull($file);
        $this->assertSame(MediaFailure::Redirected, $failure);
    }

    /**
     * **判定した IP へ、本当に繋いでいる。**
     *
     * `.invalid` は名前解決できない（RFC 6761）。取れたなら、固定の行が curl に効いている。
     */
    public function test_判定した住所へ固定して繋ぐ(): void
    {
        [$file, $failure] = $this->fetchThrough('small', 'media.invalid');

        $this->assertNull($failure, '判定した住所へ繋いでいません');
        $this->assertNotNull($file);

        $file->discard();
    }

    /** **止めてはいけない側。** 上限内のものは普通に取れる */
    public function test_上限内の応答は取れる(): void
    {
        [$file, $failure] = $this->fetchThrough('small');

        $this->assertNull($failure, '上限内の応答を止めています');
        $this->assertNotNull($file);
        $this->assertSame(1024, filesize($file->path));

        $file->discard();
    }

    /** **書きかけを残さない**（本物の中止でも） */
    public function test_中止しても書きかけを残さない(): void
    {
        $before = glob(sys_get_temp_dir().'/wxr-media-*') ?: [];

        $this->fetchThrough('declared');
        $this->fetchThrough('chunked');

        $this->assertSame($before, glob(sys_get_temp_dir().'/wxr-media-*') ?: []);
    }

    /**
     * **`fetch()` を通して**取りに行く。
     *
     * @return array{0: FetchedFile|null, 1: MediaFailure|null}
     */
    private function fetchThrough(string $path, string $host = '127.0.0.1'): array
    {
        config(['agentcms.uploads.max_kilobytes' => self::MAX_BYTES / 1024]);

        /*
         * 組み込みサーバーは `127.0.0.1` にしか立たない。**住所の守りは緩めず**、
         * 既定 `false` の seam を試験からだけ開ける（`AddressGuardSeamTest` が
         * 「開けているのは試験だけ」を固定している）。
         */
        $guard = new AddressGuard(new class implements HostResolver
        {
            public function resolve(string $host): array
            {
                return ['127.0.0.1'];
            }
        }, allowPrivate: true);

        return (new RemoteFile($guard))->fetch("http://{$host}:{$this->port}/{$path}");
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);

        $this->assertNotFalse($socket, "空きポートが取れません: {$error}");

        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    private function waitForServer(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $connection = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.1);

            if ($connection !== false) {
                fclose($connection);

                return;
            }

            usleep(100_000);
        }

        $this->fail('組み込みサーバーが立ち上がりません');
    }
}
