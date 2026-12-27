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

    /** まだ公開していない・取り下げた本文が、仮の名前で URL から読めないこと */
    public function test_in_place_never_puts_a_partial_file_in_the_public_folder(): void
    {
        [$old, $new] = [$this->package('old'), $this->package('new')];
        $whole = new LocalRemote($this->root);
        $this->inPlace($old);
        (new InPlacePublisher($whole, 'public_html'))->publish($new);
        $names = array_unique([...array_column($old->files, 'path'), ...array_column($new->files, 'path')]);
        $interrupted = 0;

        foreach (['before', 'half', 'after'] as $how) {
            for ($at = 1; $at <= $whole->operations; $at++) {
                (new Filesystem)->deleteDirectory($this->root);
                $this->inPlace($old);
                $this->assertRefused(fn () => (new InPlacePublisher(new LocalRemote($this->root, $at, $how), 'public_html'))->publish($new), "{$how} {$at}");
                $tree = array_keys($this->tree());
                $this->assertSame([], array_diff($this->publicPaths($tree), $names), "{$how} {$at}: {$whole->log[$at - 1]}");
                $interrupted += count(preg_grep('#/incoming/#', $tree) ?: []);

                // 新版をやめて旧版へ戻すと、送りかけは公開フォルダの外からも消える
                $this->inPlace($old);
                $this->assertSame([], preg_grep('#/incoming/#', array_keys($this->tree())), "{$how} {$at}");
            }
        }
        $this->assertGreaterThan(0, $interrupted); // 送りかけが 1 度も残らないなら、切る位置を見失っている
    }

    /** 送る前に一覧へ書くので、パスだけを見ると「置く前に切れた所へ、人が置いた物」を自分の物と取り違える */
    public function test_in_place_does_not_overwrite_a_file_placed_by_hand_after_a_cut(): void
    {
        $this->inPlace($this->package('old', ['price']));
        $new = $this->package('new', ['guide', 'price']);
        $this->cutBefore('replace public_html/guide/index.html', $new);
        $this->hand('public_html/guide/index.html');
        $before = $this->tree();

        foreach ([$new, $this->package('third', ['guide', 'price'])] as $package) {
            $this->assertRefused(fn () => $this->inPlace($package), '手で置いたページ', 'guide/index.html');
            $this->assertSame($before, $this->tree());
        }

        // そのページを含まない版は送れて、手で置いた物は残る
        $result = $this->inPlace($this->package('fourth', ['price']));
        $this->assertStringContainsString('guide/index.html', (string) $result->warning);
        $this->assertStringEqualsFile($this->root.'/public_html/guide/index.html', self::HAND);

        $this->inPlace($new, overwrite: true);
        $this->assertStringEqualsFile($this->root.'/public_html/guide/index.html', $new->bytes('guide/index.html'));
    }

    public function test_in_place_stops_when_a_page_it_placed_was_edited_by_hand(): void
    {
        $this->inPlace($this->package('old'));
        $this->hand('public_html/price/index.html');
        $before = $this->tree();

        $this->assertRefused(fn () => $this->inPlace($this->package('new')), '手で直したページ', '--overwrite');
        $this->assertSame($before, $this->tree());
    }

    public function test_in_place_does_not_adopt_an_identical_file_even_with_overwrite(): void
    {
        $old = $this->package('old');
        $this->hand('public_html/guide/index.html', $old->bytes('guide/index.html'));
        $this->hand('public_html/price/index.html'); // こちらは中身が違うので、上書きして自分の物にする
        $this->inPlace($old, overwrite: true);
        $this->inPlace($this->package('new', ['assets']));

        $this->assertStringEqualsFile($this->root.'/public_html/guide/index.html', $old->bytes('guide/index.html'));
        $this->assertFileDoesNotExist($this->root.'/public_html/price/index.html');
    }

    public function test_in_place_takes_over_an_old_inventory_only_after_the_public_folder_is_confirmed(): void
    {
        $this->inPlace($this->package('old'));
        $this->oldInventory(publicDir: null);
        $this->hand('public_html/guide/index.html.sgk-part', '前の仕組みが送りかけた本文');
        $this->hand('public_html/memo.html');
        $before = $this->tree();
        $new = $this->package('new', ['price']);

        $this->assertRefused(fn () => $this->inPlace($new, overwrite: true), 'public_dir の記録が無い', '--confirm-public-dir');
        $this->assertSame($before, $this->tree());

        // どの公開フォルダの物かは分かっても、中身を人が直したかは分からない
        $this->assertRefused(fn () => $this->inPlace($new, confirm: true), '中身が分からない', '--overwrite');
        $this->assertSame($before, $this->tree());

        $this->inPlace($new, overwrite: true, confirm: true);
        $public = $this->publicPaths(array_keys($this->tree()));
        $this->assertContains('memo.html', $public);
        $this->assertNotContains('guide/index.html', $public);
        $this->assertNotContains('guide/index.html.sgk-part', $public);
        $this->inPlace($this->package('third', ['price'])); // 次からは要らない
    }

    /** 前の形の一覧には中身が無く、人が直したページかどうかが分からない。黙って上書き・削除しない */
    public function test_in_place_stops_when_an_old_inventory_cannot_tell_whose_page_it_is(): void
    {
        $this->inPlace($this->package('old'));
        $this->oldInventory(publicDir: 'public_html');
        $this->hand('public_html/price/index.html');
        $this->hand('public_html/guide/index.html');
        $before = $this->tree();
        $new = $this->package('new', ['price']); // price は上書き、guide は削除になる

        try {
            $this->inPlace($new);
            $this->fail('黙って進んだ');
        } catch (PublishFailed $e) {
            foreach (['price/index.html', 'guide/index.html', '--overwrite'] as $says) {
                $this->assertStringContainsString($says, $e->getMessage());
            }
            $this->assertStringNotContainsString('_assets/', $e->getMessage()); // 名前が中身の hash なので、自分の物だと分かる
        }
        $this->assertSame($before, $this->tree());

        $this->cutBefore('replace public_html/price/index.html', $new, overwrite: true);
        $this->inPlace($new); // 1 回認めれば、途中で切れても続きは要らない
        $this->assertStringContainsString('new', (string) file_get_contents($this->root.'/public_html/price/index.html'));
        $this->assertFileDoesNotExist($this->root.'/public_html/guide/index.html');
    }

    public function test_in_place_stops_when_an_image_in_an_old_inventory_was_changed(): void
    {
        $old = $this->package('old');
        $this->inPlace($old);
        $this->oldInventory(publicDir: 'public_html');
        $this->hand('public_html/'.$this->image($old));
        $before = $this->tree();

        $this->assertRefused(fn () => $this->inPlace($old), '中身の変わった画像', $this->image($old));
        $this->assertSame($before, $this->tree());
    }

    public function test_in_place_takes_over_an_old_inventory_without_a_flag_when_the_contents_are_known(): void
    {
        $old = $this->package('old');
        $this->inPlace($old);
        $this->oldInventory(publicDir: 'public_html');
        $this->assertSame(0, $this->inPlace($old)->sent); // 公開中と同じ版なら、全部見分けが付く
        $this->inPlace($this->package('new', ['price']));
        $this->assertFileDoesNotExist($this->root.'/public_html/guide/index.html');

        $this->oldInventory(publicDir: 'elsewhere');
        $this->assertRefused(fn () => $this->inPlace($old, overwrite: true, confirm: true), '違う public_dir', 'public_dir');
    }

    /** 断られただけで、つながっているなら、送りかけた本文を残さない。ほかの残りには触らない */
    public function test_in_place_removes_what_it_was_sending_when_it_is_refused(): void
    {
        $this->inPlace($this->package('old'));
        $other = '.sitegrowkit-static/incoming/'.str_repeat('a', 32);
        $this->hand($other);
        $refuses = new LocalRemote($this->root);
        $refuses->refuse = 'replace public_html/price/index.html';
        $corrupts = new LocalRemote($this->root);
        $corrupts->corrupt = static fn (string $path, string $bytes): string => str_contains($bytes, '<html>') ? substr($bytes, 1) : $bytes;

        foreach (['断られました' => $refuses, '一致しません' => $corrupts] as $says => $remote) {
            $this->assertRefused(fn () => (new InPlacePublisher($remote, 'public_html'))->publish($this->package('new-'.md5($says))), $says, $says);
            $this->assertSame([$other], array_values(preg_grep('#/incoming/#', array_keys($this->tree())) ?: []), $says);
        }
    }

    public function test_switch_reports_a_release_that_only_has_an_old_record_and_cleans_up_after_it_is_removed(): void
    {
        $old = $this->package('old');
        $this->switch($old);
        $record = "{$this->root}/.sitegrowkit-static/releases/{$old->version}.json";
        $data = json_decode((string) file_get_contents($record), true);
        unset($data['files']); // 前の形は、版のフォルダの中身を書いていなかった
        file_put_contents($record, json_encode($data));
        $release = "releases/{$old->version}";

        $this->assertNull($this->switch($this->package('new'))->warning); // 1 つ前の版として残る間は、何も言わない
        foreach (['third', 'fourth'] as $label) {
            $this->assertStringContainsString($release, (string) $this->switch($this->package($label))->warning);
            $this->assertFileExists("{$this->root}/{$release}/price/index.html");
            $this->assertFileExists($record);
        }

        (new Filesystem)->deleteDirectory("{$this->root}/{$release}");
        $this->assertNull($this->switch($this->package('fifth'))->warning);
        $this->assertFileDoesNotExist($record);
        $this->assertFileDoesNotExist("{$this->root}/".$this->image($old));
    }

    private function inPlace(StaticPackage $package, bool $overwrite = false, bool $confirm = false): PublishResult
    {
        return (new InPlacePublisher(new LocalRemote($this->root), 'public_html'))->publish($package, $overwrite, $confirm);
    }

    /** `$operation` が届く前に切る */
    private function cutBefore(string $operation, StaticPackage $package, bool $overwrite = false): void
    {
        $copy = new Filesystem;
        $copy->copyDirectory($this->root, $this->dir.'/probe');
        $probe = new LocalRemote($this->dir.'/probe');
        (new InPlacePublisher($probe, 'public_html'))->publish($package, $overwrite);
        $copy->deleteDirectory($this->dir.'/probe');
        $at = array_search($operation, $probe->log, true);
        $this->assertIsInt($at, $operation);
        $this->assertRefused(fn () => (new InPlacePublisher(new LocalRemote($this->root, $at + 1), 'public_html'))->publish($package, $overwrite), $operation);
    }

    /** 一覧を、パスだけを書いていた前の形に戻す */
    private function oldInventory(?string $publicDir): void
    {
        $file = $this->root.'/'.InPlacePublisher::INVENTORY;
        $data = json_decode((string) file_get_contents($file), true);
        file_put_contents($file, json_encode([
            'format' => 'sitegrowkit.static-inventory/1', ...($publicDir === null ? [] : ['publicDir' => $publicDir]),
            'paths' => $data['paths'] ?? array_keys($data['files']), 'live' => $data['live'],
        ]));
    }

    /**
     * @param  list<string>  $tree
     * @return list<string>
     */
    private function publicPaths(array $tree): array
    {
        return array_values(array_map(static fn (string $p): string => substr($p, strlen('public_html/')), preg_grep('#^public_html/#', $tree) ?: []));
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
    private function assertRefused(Closure $publish, string $label, string $says = ''): void
    {
        try {
            $publish();
        } catch (PublishFailed $e) {
            $this->assertStringContainsString($says, $e->getMessage());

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
