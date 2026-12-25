<?php

declare(strict_types=1);

namespace Tests\Unit\StaticExport;

use AgentCms\Core\StaticExport\LeakScan;
use AgentCms\Core\StaticExport\StaticExporter;
use AgentCms\Core\StaticExport\StaticExportFailed;
use AgentCms\Core\StaticExport\StaticPackage;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** 書き出し部品の約束（`docs/STATIC_EXPORT.md`）。**Laravel を起動せずに**通ることも約束の一部 */
final class StaticExporterTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/sgk-export-'.bin2hex(random_bytes(6));
        $this->file('public/build/app.css', '@import "more.css"; .a{background:url(../img/bg.png?v=2)}');
        $this->file('public/build/more.css', '.b{color:#123}');
        $this->file('public/img/bg.png', 'PNG-bg');
        $this->file('public/img/a.png', 'PNG-a');
        $this->file('public/img/unused.png', 'PNG-unused');
        $this->file('public/index.php', '<?php secret');
        $this->file('outside.png', 'PNG-outside');
        $this->file('storage/media/x.png', 'PNG-x');
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->dir);
    }

    public function test_it_writes_pages_referenced_files_and_a_manifest(): void
    {
        $package = $this->export(<<<'HTML'
            <!DOCTYPE html><html><head><link rel="canonical" href="https://example.com/price">
            <link rel="stylesheet" href="http://cms.test:8180/build/app.css?id=9">
            <meta property="og:image" content="http://cms.test:8180/storage/media/x.png">
            <script type="application/ld+json">{"url":"http:\/\/cms.test:8180\/price"}</script></head>
            <body style="background:url('/img/bg.png')"><img src="/img/a.png" srcset="/img/a.png 1x, /storage/media/x.png 2x">
            <a href="/contact">問い合わせ</a><a href="/price/">料金</a><a href="https://other.example/x.png">他</a></body></html>
            HTML);

        $files = $package->contents();
        $html = $files['price/index.html'];

        // 参照された 5 つだけ。unused.png と index.php は入らない
        $this->assertCount(1 + 5, $files);
        $this->assertStringNotContainsString('unused', implode('', $files));
        $this->assertStringNotContainsString('cms.test', implode('', $files));
        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="/_assets/[0-9a-f]{32}\.css">#', $html);
        $this->assertMatchesRegularExpression('#content="https://example\.com/_assets/[0-9a-f]{32}\.png"#', $html);
        $this->assertStringContainsString('"url":"https:\/\/example.com\/price"', $html);
        $this->assertStringContainsString('href="https://example.com/price"', $html);
        $this->assertStringContainsString('href="https://other.example/x.png"', $html);

        // HTML と CSS が指す物は全部入っている
        preg_match_all('#/(_assets/[0-9a-f]{32}\.\w+)#', implode('', $files), $refs);
        $this->assertSame([], array_diff($refs[1], array_keys($files)));

        $manifest = json_decode((string) file_get_contents($package->dir.'/manifest.json'), true);
        $this->assertSame(['/contact'], $manifest['linksOutsideExport']);
        $this->assertSame($package->version, $manifest['version']);
        foreach ($manifest['files'] as $row) {
            $this->assertSame(strlen($files[$row['path']]), $row['size']);
            $this->assertSame(hash('sha256', $files[$row['path']]), $row['sha256']);
        }
    }

    public function test_the_version_depends_only_on_the_content(): void
    {
        $a = $this->export('<p>298,000円</p>', 'a', '2026-01-01T00:00:00+09:00');
        $b = $this->export('<p>298,000円</p>', 'b', '2026-02-02T00:00:00+09:00');
        $c = $this->export('<p>312,000円</p>', 'c');

        $this->assertSame($a->version, $b->version);
        $this->assertNotSame($a->version, $c->version);
    }

    public function test_a_subfolder_is_added_once_to_every_reference(): void
    {
        $package = $this->export(<<<'HTML'
            <html><head><link rel="canonical" href="https://example.com/price"><link rel="stylesheet" href="/build/app.css">
            <meta property="og:image" content="http://cms.test:8180/storage/media/x.png">
            <script type="application/ld+json">{"url":"http:\/\/cms.test:8180\/price"}</script></head>
            <body><img src="/img/a.png" srcset="/img/a.png 1x"><a href="/guide">案内</a><a href="https://example.com/school/price">料金</a>
            <a href="//other.example/x">他</a><a href="http://cms.test:8180/school">同じ名前のページ</a></body></html>
            HTML, publicUrl: 'https://example.com/school', origins: ['http://example.com', 'https://example.com', 'http://cms.test:8180']);
        $files = $package->contents();
        $all = implode('', $files);

        $this->assertStringContainsString('href="https://example.com/school/price">料金', $files['price/index.html']);
        $this->assertStringContainsString('rel="canonical" href="https://example.com/school/price"', $files['price/index.html']);
        $this->assertStringContainsString('"url":"https:\/\/example.com\/school\/price"', $files['price/index.html']);
        $this->assertStringContainsString('href="/school/guide"', $files['price/index.html']);
        $this->assertStringContainsString('href="//other.example/x"', $files['price/index.html']);
        $this->assertMatchesRegularExpression('#content="https://example\.com/school/_assets/[0-9a-f]{32}\.png"#', $files['price/index.html']);
        // 親機の /school というページは、サブフォルダの下の /school になる
        $this->assertStringContainsString('href="https://example.com/school/school">同じ', $files['price/index.html']);
        $this->assertStringNotContainsString('cms.test', $all);
        $this->assertSame(1, substr_count($all, 'school/school'));
        // 画像・CSS（CSS の中の参照も）は全部サブフォルダの下で、実物がある
        $this->assertSame(0, preg_match('#(?<!/school)/_assets/#', $all));
        preg_match_all('#/school/(_assets/[0-9a-f]{32}\.\w+)#', $all, $refs);
        $this->assertGreaterThanOrEqual(5, count($refs[1]));
        $this->assertSame([], array_diff($refs[1], array_keys($files)));
    }

    public function test_xserver_rules_are_added_only_when_chosen_and_never_at_the_top(): void
    {
        $html = '<img src="/img/a.png">';
        $plain = $this->export($html);
        $chosen = $this->export($html, 'xserver', server: 'xserver');

        $this->assertSame([], preg_grep('/htaccess/', array_column($plain->files, 'path')) ?: []);
        $this->assertSame(
            ['_assets/.htaccess' => 'config', 'price/.htaccess' => 'config'],
            array_column(array_filter($chosen->files, static fn (array $f): bool => $f['kind'] === 'config'), 'kind', 'path'),
        );
        $this->assertStringContainsString('"no-cache"', $chosen->bytes('price/.htaccess'));
        $this->assertStringContainsString('immutable', $chosen->bytes('_assets/.htaccess'));

        // assets という名前のページは、画像ではなくページとして扱う
        $named = $this->export($html, 'named', server: 'xserver', page: '/assets');
        $this->assertStringContainsString('"no-cache"', $named->bytes('assets/.htaccess'));

        $this->expectException(StaticExportFailed::class);
        $this->export($html, 'typo', server: 'xsrever');
    }

    /** @return array<string, array{0: string, 1: string, 2?: string}> */
    public static function refused(): array
    {
        return [
            '無い画像' => ['<img src="/img/none.png">', '見つかりません'],
            '置き場所の外' => ['<img src="/../outside.png">', '見つかりません'],
            '符号化した外' => ['<img src="/img/%2e%2e/%2e%2e/outside.png">', '見つかりません'],
            'フォーム' => ['<form method="post" action="/contact"></form>', 'フォーム'],
            '画像の置き場所と同じ名前' => ['<p>x</p>', '画像の置き場所', '/_assets'],
            '別の内部の住所' => ['<p>http://192.168.1.20/admin</p>', '内部の住所'],
            'localhost' => ['<!-- localhost:5173 -->', '内部の住所'],
            '鍵' => ['<pre>-----BEGIN '.'OPENSSH PRIVATE KEY-----</pre>', '鍵'],
            '手元の場所' => ['<!-- /Users/someone/site -->', '手元のファイルの場所'],
        ];
    }

    #[DataProvider('refused')]
    public function test_it_refuses_and_leaves_no_manifest(string $html, string $reason, string $page = '/price'): void
    {
        try {
            $this->export($html, page: $page);
            $this->fail('書き出せてしまった');
        } catch (StaticExportFailed $e) {
            $this->assertStringContainsString($reason, $e->getMessage());
            $this->assertStringNotContainsString('192.168', $e->getMessage());
            $this->assertFileDoesNotExist($this->dir.'/out/manifest.json');
        }
    }

    public function test_a_symlink_out_of_the_public_folder_is_not_followed(): void
    {
        symlink($this->dir.'/outside.png', $this->dir.'/public/img/link.png');

        $this->expectException(StaticExportFailed::class);
        $this->export('<img src="/img/link.png">');
    }

    public function test_opening_a_package_detects_changed_and_missing_files(): void
    {
        $package = $this->export('<p>298,000円</p>');
        $this->assertSame($package->version, StaticPackage::open($package->dir)->version);

        file_put_contents($package->dir.'/files/price/index.html', '<p>1円</p>');
        $this->expectException(StaticExportFailed::class);
        StaticPackage::open($package->dir);
    }

    public function test_needles_do_not_match_the_tail_of_a_longer_number_and_never_echo_the_value(): void
    {
        $needles = [['label' => '下書き', 'value' => '98,000円']];

        $this->assertSame([], LeakScan::needles(['p.html' => '<td>298,000円</td>'], $needles));
        $this->assertSame(['下書き: p.html'], LeakScan::needles(['p.html' => '<td>298,000円</td><td>98,000円</td>'], $needles));
    }

    /** @param list<string> $origins */
    private function export(string $html, string $out = 'out', string $at = '2026-01-01T00:00:00+09:00', string $publicUrl = 'https://example.com', array $origins = ['http://cms.test:8180'], string $server = '', string $page = '/price'): StaticPackage
    {
        $this->file('input/pages/0.html', $html);
        $this->file('input/input.json', (string) json_encode([
            'format' => 'sitegrowkit.static-input/1',
            'publicUrl' => $publicUrl,
            'renderedAt' => $at,
            'internalOrigins' => $origins,
            'server' => $server,
            'assetRoots' => [
                ['urlPrefix' => '/', 'dir' => $this->dir.'/public'],
                ['urlPrefix' => '/storage/', 'dir' => $this->dir.'/storage'],
            ],
            'pages' => [['path' => $page, 'source' => 'pages/0.html']],
        ]));

        return (new StaticExporter)->export($this->dir.'/input', $this->dir.'/'.$out);
    }

    private function file(string $path, string $bytes): void
    {
        (new Filesystem)->ensureDirectoryExists(dirname($this->dir.'/'.$path));
        file_put_contents($this->dir.'/'.$path, $bytes);
    }
}
