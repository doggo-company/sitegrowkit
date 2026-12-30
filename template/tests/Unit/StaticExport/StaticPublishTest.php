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
            $this->assertMatchesRegularExpression('#^((read|replace) public_html/(campaign|guide|price)/|(read|write) \.sitegrowkit-static/incoming/)#', $operation);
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

    /** 置き換えの直前に HTML を受け取った訪問者が、後から画像を取りに来る */
    public function test_the_previous_images_stay_for_one_generation_in_both_modes(): void
    {
        $third = $this->package('third');

        foreach (['switch' => 'current', 'in-place' => 'public_html'] as $mode => $public) {
            $remote = new LocalRemote("{$this->dir}/{$mode}");
            $publish = fn (StaticPackage $p) => $mode === 'switch'
                ? (new SwitchedReleasePublisher($remote))->publish($p)
                : (new InPlacePublisher($remote, 'public_html'))->publish($p);
            $has = fn (StaticPackage $p): bool => is_file("{$this->dir}/{$mode}/{$public}/".$this->image($p));

            $publish($this->old);
            $publish($this->new);
            $this->assertSame([true, true], [$has($this->old), $has($this->new)], $mode);
            $publish($this->new); // 同じ版の送り直しでは減らない
            $this->assertTrue($has($this->old), $mode);
            $publish($third);
            $this->assertSame([false, true, true], [$has($this->old), $has($this->new), $has($third)], $mode);

            $publish($this->new); // 前の版へ戻す
            $this->assertSame('new', $this->state("{$this->dir}/{$mode}/{$public}"));
            $this->assertTrue($has($third), $mode);
        }
    }

    public function test_in_place_keeps_the_images_of_a_version_that_was_cut_while_visible(): void
    {
        $root = $this->dir.'/site';
        (new InPlacePublisher(new LocalRemote($root), 'public_html'))->publish($this->old);
        $probe = new LocalRemote($this->dir.'/probe');
        (new InPlacePublisher($probe, 'public_html'))->publish($this->old);
        $from = $probe->operations;
        (new InPlacePublisher($probe, 'public_html'))->publish($this->new);
        $first = array_search('replace public_html/campaign/index.html', array_slice($probe->log, $from), true);
        $this->assertIsInt($first);

        try {
            (new InPlacePublisher(new LocalRemote($root, $first + 1, 'after'), 'public_html'))->publish($this->new);
            $this->fail('切れていない');
        } catch (PublishFailed) {
        }
        $this->assertStringContainsString('new', (string) file_get_contents($root.'/public_html/campaign/index.html'));
        (new InPlacePublisher(new LocalRemote($root), 'public_html'))->publish($this->package('third'));

        $this->assertFileExists($root.'/public_html/'.$this->image($this->new));
    }

    public function test_switch_removes_nothing_from_the_images_when_a_list_is_unreadable(): void
    {
        $remote = new LocalRemote($this->dir.'/site');
        $publisher = new SwitchedReleasePublisher($remote);
        $publisher->publish($this->old);
        $publisher->publish($this->new);
        file_put_contents($this->dir."/site/.sitegrowkit-static/releases/{$this->new->version}.json", '{');
        $publisher->publish($this->package('third'));

        $this->assertFileExists($this->dir.'/site/'.$this->image($this->old));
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
            $remote->corrupt = static fn (string $path, string $bytes): string => str_contains($bytes, '<html>') ? substr($bytes, 1) : $bytes;

            try {
                $publish($remote, $this->new);
                $this->fail('壊れた送信が公開された');
            } catch (PublishFailed $e) {
                $this->assertStringContainsString('一致しません', $e->getMessage());
            }

            foreach (self::PAGES as $page) {
                $this->assertStringContainsString('old', (string) file_get_contents("{$root}/{$public}/{$page}/index.html"));
            }
        }
    }

    public function test_in_place_deletes_only_what_it_placed_even_after_a_cut_and_a_different_version(): void
    {
        $root = $this->dir.'/site';
        (new Filesystem)->ensureDirectoryExists($root.'/public_html');
        file_put_contents($root.'/public_html/keep.html', '元からある');
        (new InPlacePublisher(new LocalRemote($root), 'public_html'))->publish($this->old);

        // 新しい版の画像だけ置かれたところで切れ、そのあと**別の版**を送る
        $probe = new LocalRemote($this->dir.'/probe');
        (new Filesystem)->copyDirectory($root, $this->dir.'/probe');
        (new InPlacePublisher($probe, 'public_html'))->publish($this->new);
        $placed = array_search('replace public_html/'.$this->image($this->new), $probe->log, true);
        $this->assertIsInt($placed);
        try {
            (new InPlacePublisher(new LocalRemote($root, $placed + 1, 'after'), 'public_html'))->publish($this->new);
            $this->fail('切れていない');
        } catch (PublishFailed) {
        }
        $this->assertFileExists($root.'/public_html/'.$this->image($this->new));
        $third = $this->package('third');
        (new InPlacePublisher(new LocalRemote($root), 'public_html'))->publish($third);

        $left = static function () use ($root): array {
            $files = array_map(fn (\SplFileInfo $f): string => str_replace($root.'/public_html/', '', $f->getPathname()), (new Filesystem)->allFiles($root.'/public_html'));
            sort($files);

            return $files;
        };
        // 公開し終えた版（old）の画像だけが 1 世代残る。途中で切れた版（new）の画像は残らない
        $expected = [...array_column($third->files, 'path'), $this->image($this->old), 'keep.html'];
        sort($expected);
        $this->assertSame($expected, $left());

        $fourth = $this->package('fourth');
        (new InPlacePublisher(new LocalRemote($root), 'public_html'))->publish($fourth);
        $expected = [...array_column($fourth->files, 'path'), $this->image($third), 'keep.html'];
        sort($expected);
        $this->assertSame($expected, $left());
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
        $cases = ['使えないパス' => ['../../etc/passwd' => []], '読めません' => ['price/index.html' => ['not-a-hash']]];

        foreach ($cases as $says => $files) {
            file_put_contents($root.'/.sitegrowkit-static/inventory.json', json_encode([
                'format' => 'sitegrowkit.static-inventory/2', 'publicDir' => 'public_html', 'files' => $files, 'live' => [],
            ]));

            try {
                (new InPlacePublisher(new LocalRemote($root), 'public_html'))->publish($this->new);
                $this->fail("止まらなかった: {$says}");
            } catch (PublishFailed $e) {
                $this->assertStringContainsString($says, $e->getMessage());
                $this->assertDirectoryDoesNotExist($root.'/public_html');
            }
        }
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

    private function image(StaticPackage $package): string
    {
        return array_values(array_filter(array_column($package->files, 'path'), static fn (string $p): bool => str_ends_with($p, '.png')))[0];
    }

    /** 公開側から見て全ページが開くことを確かめ、新旧どちらかを返す */
    private function state(string $public): string
    {
        clearstatcache();
        $versions = [];

        foreach (self::PAGES as $page) {
            $html = (string) file_get_contents("{$public}/{$page}/index.html");
            if (preg_match('#<b>(old|new)</b>.*src="(/_assets/[^"]+)".*</html>$#s', $html, $m) !== 1) {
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
