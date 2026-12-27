<?php

declare(strict_types=1);

namespace Tests\Unit\StaticExport;

use AgentCms\Core\StaticExport\StaticExporter;
use AgentCms\Core\StaticExport\StaticPackage;
use AgentCms\Core\StaticPublish\InPlacePublisher;
use AgentCms\Core\StaticPublish\PublishFailed;
use AgentCms\Core\StaticPublish\PublishResult;
use AgentCms\Core\StaticPublish\SwitchedReleasePublisher;
use Closure;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;
use Tests\Support\LocalRemote;

/** 消す・上書きするのは、自分の記録にある物だけ。名前の形が同じでも、他人の物には触らない */
final class StaticPublishOwnershipTest extends TestCase
{
    private const HAND = '手で置いた物';

    private string $dir;

    private string $root;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/sgk-owner-'.bin2hex(random_bytes(6));
        $this->root = $this->dir.'/site';
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->dir);
    }

    public function test_a_page_named_assets_does_not_change_before_the_switch(): void
    {
        [$old, $new] = [$this->package('old'), $this->package('new')];
        $at = 0;

        // 毎回まっさらな所へ旧版を置き、切る位置を付け替えの直前まで 1 つずつ後ろへずらす
        do {
            (new Filesystem)->deleteDirectory($this->root);
            $this->switch($old);
            $remote = new LocalRemote($this->root, ++$at);
            $this->assertRefused(fn () => (new SwitchedReleasePublisher($remote))->publish($new), "切れていない: {$at}");
            foreach (['assets', 'price'] as $page) {
                $this->assertStringContainsString('old', (string) file_get_contents("{$this->root}/current/{$page}/index.html"), $remote->log[$at - 1]);
            }
        } while ($remote->log[$at - 1] !== 'replace current');

        $this->switch($new);
        $this->assertStringContainsString('new', (string) file_get_contents("{$this->root}/current/assets/index.html"));
    }

    public function test_switch_leaves_files_that_only_look_like_its_own(): void
    {
        $hand = [
            '_assets/'.str_repeat('a', 32).'.jpg', '_assets/'.str_repeat('a', 32).'.jpg.sgk-part',
            'assets/'.str_repeat('a', 32).'.jpg', 'releases/'.str_repeat('b', 16).'/index.html',
        ];
        array_map(fn (string $path) => $this->hand($path), $hand);
        $old = $this->package('old');
        $this->switch($old);
        $inside = "releases/{$old->version}/memo.html"; // 自分の版のフォルダへ、人が後から置いた物
        $this->hand($inside);
        $this->switch($this->package('new'));
        $this->assertSame(1, $this->switch($this->package('third'))->deleted);

        foreach ([...$hand, $inside] as $path) {
            $this->assertStringEqualsFile("{$this->root}/{$path}", self::HAND, $path);
        }
        // 自分が置いた物は消えている
        $this->assertFileDoesNotExist("{$this->root}/releases/{$old->version}/price");
        $this->assertFileDoesNotExist("{$this->root}/".$this->image($old));
        $this->assertFileDoesNotExist("{$this->root}/.sitegrowkit-static/releases/{$old->version}.json");
    }

    public function test_switch_does_not_adopt_an_identical_file_that_was_already_there(): void
    {
        $old = $this->package('old');
        $image = $this->image($old);
        $this->hand($image, $old->bytes($image));

        foreach ([$old, $this->package('new'), $this->package('third')] as $package) {
            $this->switch($package);
        }

        $this->assertStringEqualsFile("{$this->root}/{$image}", $old->bytes($image));
    }

    public function test_switch_stops_before_touching_anything_that_is_not_its_own(): void
    {
        $new = $this->package('new');
        $cases = [
            '同じ名前の画像' => fn () => $this->hand($this->image($new)),
            '同じ名前の版' => fn () => $this->hand("releases/{$new->version}/index.html"),
            'ほかの仕組みの current' => function (): void {
                $this->hand('releases/20260101-000000/index.html');
                symlink('releases/20260101-000000', $this->root.'/current');
            },
            'ほかの仕組みの current.next' => function (): void {
                $this->hand('elsewhere/index.html');
                symlink('elsewhere', $this->root.'/current.next');
            },
        ];

        foreach ($cases as $name => $prepare) {
            (new Filesystem)->deleteDirectory($this->root);
            $prepare();
            $before = $this->tree();
            $this->assertRefused(fn () => $this->switch($new), $name);
            $this->assertSame($before, $this->tree(), $name);
        }
    }

    public function test_in_place_stops_when_the_public_folder_changed_or_was_not_recorded(): void
    {
        (new InPlacePublisher(new LocalRemote($this->root), 'public_html/test'))->publish($this->package('old'));
        $this->hand('public_html/price/index.html');
        $this->hand('public_html/guide/index.html');
        $before = $this->tree();
        $new = $this->package('new', ['price']);

        foreach ([false, true] as $overwrite) {
            $this->assertRefused(fn () => (new InPlacePublisher(new LocalRemote($this->root), 'public_html'))->publish($new, $overwrite), 'public_dir');
        }
        $this->assertSame($before, $this->tree());

        $inventory = $this->root.'/'.InPlacePublisher::INVENTORY;
        $data = json_decode((string) file_get_contents($inventory), true);
        unset($data['publicDir']);
        file_put_contents($inventory, json_encode($data));
        $this->assertRefused(fn () => (new InPlacePublisher(new LocalRemote($this->root), 'public_html/test'))->publish($new), 'public_dir');
    }

    public function test_in_place_does_not_adopt_an_identical_file_that_was_already_there(): void
    {
        $old = $this->package('old');
        $image = $this->image($old);
        foreach (['guide/index.html', $image] as $path) {
            $this->hand("public_html/{$path}", $old->bytes($path));
        }

        foreach ([$old, $old, $this->package('new', ['price']), $this->package('third', ['price'])] as $package) {
            (new InPlacePublisher(new LocalRemote($this->root), 'public_html'))->publish($package);
        }

        foreach (['guide/index.html', $image] as $path) {
            $this->assertStringEqualsFile("{$this->root}/public_html/{$path}", $old->bytes($path));
        }
        $this->assertFileDoesNotExist("{$this->root}/public_html/assets/index.html"); // 自分が置いたページは消える
    }

    /** 取り下げたページの中身が、仮の名前で公開フォルダに残らないこと */
    public function test_in_place_removes_the_partial_file_of_a_page_that_was_withdrawn(): void
    {
        $partial = $this->root.'/public_html/secret/index.html.sgk-part';
        $publish = fn (StaticPackage $p, ?int $cutAt = null) => (new InPlacePublisher(new LocalRemote($this->root, $cutAt), 'public_html'))->publish($p);
        $with = $this->package('with', ['secret']);

        for ($at = 1; ! is_file($partial); $at++) {
            (new Filesystem)->deleteDirectory($this->root);
            $this->assertRefused(fn () => $publish($with, $at), "切れていない: {$at}");
        }
        $publish($this->package('without', ['price']));

        $this->assertFileDoesNotExist($partial);
    }

    private function switch(StaticPackage $package): PublishResult
    {
        return (new SwitchedReleasePublisher(new LocalRemote($this->root)))->publish($package);
    }

    private function hand(string $path, string $bytes = self::HAND): void
    {
        (new Filesystem)->ensureDirectoryExists(dirname("{$this->root}/{$path}"));
        file_put_contents("{$this->root}/{$path}", $bytes);
    }

    /** @param Closure(): mixed $publish */
    private function assertRefused(Closure $publish, string $label): void
    {
        try {
            $publish();
        } catch (PublishFailed $e) {
            $this->assertNotSame('', $e->getMessage());

            return;
        }
        $this->fail("止まらなかった: {$label}");
    }

    /** @return array<string, string> */
    private function tree(): array
    {
        $tree = [];
        foreach ((new Filesystem)->allFiles($this->root, true) as $file) {
            $tree[$file->getRelativePathname()] = $file->getContents();
        }
        ksort($tree);

        return $tree;
    }

    private function image(StaticPackage $package): string
    {
        return array_values(array_filter(array_column($package->files, 'path'), static fn (string $p): bool => str_ends_with($p, '.png')))[0];
    }

    /** @param list<string> $pages */
    private function package(string $label, array $pages = ['assets', 'guide', 'price']): StaticPackage
    {
        $files = new Filesystem;
        $in = "{$this->dir}/in-{$label}";
        $files->ensureDirectoryExists($in.'/pages');
        $files->ensureDirectoryExists($in.'/public');
        file_put_contents($in.'/public/table.png', str_repeat($label, 100));
        foreach ($pages as $page) {
            file_put_contents("{$in}/pages/{$page}.html", "<html><b>{$label}</b><img src=\"/table.png\"></html>");
        }
        file_put_contents($in.'/input.json', json_encode([
            'format' => 'sitegrowkit.static-input/1', 'publicUrl' => 'https://example.com', 'renderedAt' => '2026-01-01T00:00:00+09:00',
            'internalOrigins' => [], 'assetRoots' => [['urlPrefix' => '/', 'dir' => $in.'/public']],
            'pages' => array_map(static fn (string $p): array => ['path' => "/{$p}", 'source' => "pages/{$p}.html"], $pages),
        ]));

        return (new StaticExporter)->export($in, "{$this->dir}/out-{$label}");
    }
}
