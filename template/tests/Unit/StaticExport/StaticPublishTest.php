<?php

declare(strict_types=1);

namespace Tests\Unit\StaticExport;

use AgentCms\Core\StaticExport\StaticExporter;
use AgentCms\Core\StaticExport\StaticPackage;
use AgentCms\Core\StaticPublish\InPlacePublisher;
use AgentCms\Core\StaticPublish\PublishFailed;
use AgentCms\Core\StaticPublish\SwitchedReleasePublisher;
use Closure;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;
use Tests\Support\LocalRemote;

/**
 * 送信を**全部の操作の位置で**切り、その時点の公開側を確かめる。
 *
 * 本物の SFTP と HTTP での同じ試験は `scripts/static-publish-drill/`（kit だけ・Docker が要る）。
 */
final class StaticPublishTest extends TestCase
{
    private const PAGES = ['campaign', 'guide', 'price'];

    private string $dir;

    private StaticPackage $old;

    private StaticPackage $new;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/sgk-publish-'.bin2hex(random_bytes(6));
        $this->old = $this->package('old');
        $this->new = $this->package('new');
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->dir);
    }

    public function test_switch_never_shows_a_mix_wherever_it_is_cut(): void
    {
        $seen = $this->cutEverywhere(
            fn (LocalRemote $r, StaticPackage $p) => (new SwitchedReleasePublisher($r))->publish($p),
            'current',
        );

        $this->assertSame(['new', 'old'], $this->keys($seen));
    }

    public function test_in_place_keeps_every_page_open_and_mixes_only_between_the_first_and_last_page(): void
    {
        $seen = $this->cutEverywhere(
            fn (LocalRemote $r, StaticPackage $p) => (new InPlacePublisher($r, 'public_html'))->publish($p),
            'public_html',
        );

        // 混ざりは**起きる**（この方式の限界）。起きなくなったら、試験が切る位置を見失っている
        $this->assertSame(['mixed', 'new', 'old'], $this->keys($seen));
        foreach ($seen['mixed'] as $operation) {
            $this->assertMatchesRegularExpression('#^(read|write|replace) public_html/(campaign|guide|price)/#', $operation);
        }
    }

    public function test_switch_keeps_the_previous_release_and_removes_older_ones(): void
    {
        $remote = new LocalRemote($this->dir.'/site');
        $publisher = new SwitchedReleasePublisher($remote);
        (new Filesystem)->ensureDirectoryExists($this->dir.'/site/releases/not-ours');

        $publisher->publish($this->old);
        $publisher->publish($this->new);
        $third = $this->package('third');
        $this->assertSame(1, $publisher->publish($third)->deleted);

        $names = $remote->names('releases');
        sort($names);
        $expected = [$this->new->version, 'not-ours', $third->version];
        sort($expected);
        $this->assertSame($expected, $names);
    }

    public function test_corrupted_upload_is_not_published(): void
    {
        foreach (['switch' => 'current', 'in-place' => 'public_html'] as $mode => $public) {
            $root = $this->dir.'/'.$mode;
            $publish = fn (LocalRemote $r, StaticPackage $p) => $mode === 'switch'
                ? (new SwitchedReleasePublisher($r))->publish($p)
                : (new InPlacePublisher($r, 'public_html'))->publish($p);
            $publish(new LocalRemote($root), $this->old);

            $remote = new LocalRemote($root);
            $remote->corrupt = static fn (string $path, string $bytes): string => str_contains($path, 'price/') ? substr($bytes, 1) : $bytes;

            try {
                $publish($remote, $this->new);
                $this->fail('壊れた送信が公開された');
            } catch (PublishFailed $e) {
                $this->assertStringContainsString('一致しません', $e->getMessage());
            }

            $this->assertStringContainsString('old', (string) file_get_contents("{$root}/{$public}/price/index.html"));
        }
    }

    public function test_in_place_deletes_only_what_it_placed_even_after_a_cut_and_a_different_version(): void
    {
        $root = $this->dir.'/site';
        (new Filesystem)->ensureDirectoryExists($root.'/public_html');
        file_put_contents($root.'/public_html/keep.html', '元からある');
        (new InPlacePublisher(new LocalRemote($root), 'public_html'))->publish($this->old);

        // 新しい版の画像だけ置かれたところで切れ、そのあと**別の版**を送る
        try {
            (new InPlacePublisher(new LocalRemote($root, 14), 'public_html'))->publish($this->new);
            $this->fail('切れていない');
        } catch (PublishFailed) {
        }
        $third = $this->package('third');
        (new InPlacePublisher(new LocalRemote($root), 'public_html'))->publish($third);

        $files = array_map(fn (\SplFileInfo $f): string => str_replace($root.'/public_html/', '', $f->getPathname()), (new Filesystem)->allFiles($root.'/public_html'));
        $left = array_values(array_filter($files, static fn (string $f): bool => ! str_ends_with($f, '.sgk-part')));
        sort($left);
        $expected = [...array_column($third->files, 'path'), 'keep.html'];
        sort($expected);
        $this->assertSame($expected, $left);
    }

    public function test_in_place_refuses_to_overwrite_files_it_did_not_place(): void
    {
        $root = $this->dir.'/site';
        (new Filesystem)->ensureDirectoryExists($root.'/public_html/price');
        file_put_contents($root.'/public_html/price/index.html', '元からある');
        $publisher = new InPlacePublisher(new LocalRemote($root), 'public_html');

        try {
            $publisher->publish($this->new);
            $this->fail('上書きした');
        } catch (PublishFailed $e) {
            $this->assertStringContainsString('--overwrite', $e->getMessage());
            $this->assertStringEqualsFile($root.'/public_html/price/index.html', '元からある');
        }

        $publisher->publish($this->new, overwriteUnknown: true);
        $this->assertStringContainsString('new', (string) file_get_contents($root.'/public_html/price/index.html'));
    }

    public function test_in_place_refuses_a_tampered_inventory(): void
    {
        $root = $this->dir.'/site';
        (new Filesystem)->ensureDirectoryExists($root.'/.sitegrowkit-static');
        file_put_contents($root.'/.sitegrowkit-static/inventory.json', json_encode([
            'format' => 'sitegrowkit.static-inventory/1', 'paths' => ['../../etc/passwd'],
        ]));

        $this->expectException(PublishFailed::class);
        (new InPlacePublisher(new LocalRemote($root), 'public_html'))->publish($this->new);
    }

    /**
     * 旧版を公開した状態から新版を送り、N 番目の操作で切る。N は最初から最後まで全部。
     *
     * @param  Closure(LocalRemote, StaticPackage): mixed  $publish
     * @return array<string, list<string>> 見えた状態 => 切った操作
     */
    private function cutEverywhere(Closure $publish, string $public): array
    {
        $whole = new LocalRemote($this->dir.'/whole');
        $publish(new LocalRemote($this->dir.'/whole'), $this->old);
        $publish($whole, $this->new);
        $this->assertGreaterThan(20, $whole->operations);
        $seen = [];

        foreach (['before', 'half', 'after'] as $how) {
            for ($at = 1; $at <= $whole->operations; $at++) {
                $root = "{$this->dir}/{$how}-{$at}";
                $publish(new LocalRemote($root), $this->old);
                $remote = new LocalRemote($root, $at, $how);

                try {
                    $publish($remote, $this->new);
                } catch (PublishFailed) {
                    // 片付けの途中で切れたときは、公開は済んでいるので投げない（warning）
                }

                $seen[$this->state($root.'/'.$public)][] = $remote->log[$at - 1];

                // もう一度送れば必ず揃う
                $publish(new LocalRemote($root), $this->new);
                $this->assertSame('new', $this->state($root.'/'.$public), "{$how} {$at}");
            }
        }

        return $seen;
    }

    /** 公開側から見て全ページが開くことを確かめ、新旧どちらかを返す */
    private function state(string $public): string
    {
        clearstatcache();
        $versions = [];

        foreach (self::PAGES as $page) {
            $html = (string) file_get_contents("{$public}/{$page}/index.html");
            if (preg_match('#<b>(old|new)</b>.*src="(/assets/[^"]+)".*</html>$#s', $html, $m) !== 1) {
                $this->fail("{$page} が欠けている");
            }
            $this->assertStringEqualsFile($public.$m[2], str_repeat($m[1], 100), "{$page} の画像が違う");
            $versions[$m[1]] = true;
        }

        return count($versions) === 1 ? (string) array_key_first($versions) : 'mixed';
    }

    /**
     * @param  array<string, list<string>>  $seen
     * @return list<string>
     */
    private function keys(array $seen): array
    {
        $keys = array_keys($seen);
        sort($keys);

        return $keys;
    }

    private function package(string $label): StaticPackage
    {
        $files = new Filesystem;
        $in = "{$this->dir}/in-{$label}";
        $files->ensureDirectoryExists($in.'/pages');
        $files->ensureDirectoryExists($in.'/public');
        file_put_contents($in.'/public/table.png', str_repeat($label, 100));

        foreach (self::PAGES as $page) {
            file_put_contents("{$in}/pages/{$page}.html", "<html><b>{$label}</b><img src=\"/table.png\"></html>");
        }

        file_put_contents($in.'/input.json', json_encode([
            'format' => 'sitegrowkit.static-input/1', 'publicUrl' => 'https://example.com', 'renderedAt' => '2026-01-01T00:00:00+09:00',
            'internalOrigins' => [], 'assetRoots' => [['urlPrefix' => '/', 'dir' => $in.'/public']],
            'pages' => array_map(static fn (string $p): array => ['path' => "/{$p}", 'source' => "pages/{$p}.html"], self::PAGES),
        ]));

        return (new StaticExporter)->export($in, "{$this->dir}/out-{$label}");
    }
}
