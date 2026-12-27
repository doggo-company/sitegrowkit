<?php

declare(strict_types=1);

namespace Tests\Feature\StaticExport;

use AgentCms\Core\StaticExport\LeakScan;
use AgentCms\Core\StaticExport\StaticPackage;
use App\Support\StaticExport\ForbiddenTexts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Support\StaticSampleSite;
use Tests\TestCase;

final class StaticExportCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $out;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public', ['url' => 'http://cms-host.test:8180/storage']);
        config()->set('app.url', 'http://cms-host.test:8180');
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $this->out = sys_get_temp_dir().'/sgk-command-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->out);
        parent::tearDown();
    }

    public function test_it_exports_only_what_is_published(): void
    {
        $site = new StaticSampleSite;
        $site->create('price', '298,000円');
        $site->publish('price');
        $site->draftPrice('price', '312,000円');      // 公開済みページの下書き
        $site->create('guide', '333,000円');          // 一度も公開していない
        $site->create('campaign', '344,000円');       // 予約前
        $site->publish('campaign', now()->addDay()->toIso8601String());
        config()->set('session.driver', 'database');
        $before = DB::table('sessions')->count();

        $package = $this->export(['price']);
        $all = implode('', $package->contents());

        $this->assertStringContainsString('298,000円', $all);
        $this->assertStringContainsString(StaticSampleSite::NAME, $all);
        foreach (['312,000円', '333,000円', '344,000円', 'cms-host.test', (string) config('app.key')] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $all);
        }

        // 上の 0 件が「探せていない」からではないこと: 検査は 3 つとも知っている
        $values = array_column(app(ForbiddenTexts::class)->unpublished(), 'value');
        foreach (['312,000円', '333,000円', '344,000円'] as $hidden) {
            $this->assertContains($hidden, $values);
        }
        $this->assertNotContains('298,000円', $values);
        $this->assertContains(config('app.key'), array_column(app(ForbiddenTexts::class)->secrets(), 'value'));

        // 画像も公開中の物だけ（下書きが指す画像は入らない）
        $hashes = array_column($package->files, 'sha256');
        $image = static fn (string $price): string => hash('sha256', (string) Storage::disk('public')->get(StaticSampleSite::imagePath($price)));
        $this->assertContains($image('298,000円'), $hashes);
        $this->assertNotContains($image('312,000円'), $hashes);
        $this->assertSame($before, DB::table('sessions')->count());
    }

    public function test_it_exports_for_a_subfolder_with_server_rules(): void
    {
        $site = new StaticSampleSite;
        $site->create('price', '298,000円');
        $site->publish('price');

        $this->assertSame(0, Artisan::call('agentcms:static-export', [
            '--page' => ['price'], '--public-url' => 'https://example.com/school', '--server' => 'xserver', '--out' => $this->out,
        ]), Artisan::output());
        $package = StaticPackage::open((glob($this->out.'/*') ?: [''])[0]);
        $html = $package->bytes('price/index.html');

        $this->assertContains('price/.htaccess', array_column($package->files, 'path'));
        $this->assertStringContainsString('https://example.com/school/price', $html);
        $this->assertSame(0, preg_match('#(?<!/school)/_assets/[0-9a-f]{32}#', $html));
        $this->assertSame(0, preg_match('#https?://example\.com(?!/school)#', $html));
    }

    /** 版が毎回変わると、続けて 2 回公開しただけで、戻し先の前の版が公開先から消える */
    public function test_exporting_the_same_content_twice_gives_the_same_version(): void
    {
        $site = new StaticSampleSite;
        $site->create('price', '298,000円');
        $site->publish('price');

        // nonce を付けるのは本物の Vite だけ（ふだんの試験では外してある）。build が無くても動くよう、見本の build を使う
        $public = $this->out.'-public';
        File::ensureDirectoryExists($public.'/build');
        File::put($public.'/build/public.css', 'body{color:#111}');
        File::put($public.'/build/manifest.json', (string) json_encode(array_map(
            static fn (string $src): array => ['file' => 'public.css', 'src' => $src],
            array_combine($entries = ['resources/css/public.css', 'resources/css/document.css'], $entries),
        )));
        File::isDirectory(public_path('imported')) && File::copyDirectory(public_path('imported'), $public.'/imported');
        $this->app->usePublicPath($public);
        $this->withVite();

        try {
            $this->assertStringContainsString('nonce="', (string) $this->get('/price')->assertOk()->getContent());
            $first = $this->export(['price']);
            $this->travel(1)->hours();

            $this->assertSame($first->version, $this->export(['price'])->version);
            $this->assertStringNotContainsString('nonce=', implode('', $first->contents()));
        } finally {
            File::deleteDirectory($public);
        }
    }

    public function test_unpublished_and_unknown_pages_are_refused(): void
    {
        $site = new StaticSampleSite;
        $site->create('guide', '333,000円');
        $site->create('campaign', '344,000円');
        $site->publish('campaign', now()->addDay()->toIso8601String());

        foreach (['guide', 'campaign', 'login', 'nothing'] as $slug) {
            $this->assertSame(1, Artisan::call('agentcms:static-export', $this->arguments([$slug])), $slug);
        }
        $this->assertSame([], glob($this->out.'/*'));
    }

    public function test_a_leak_stops_the_export_without_printing_the_text(): void
    {
        $site = new StaticSampleSite;
        $site->create('price', '298,000円');
        $site->publish('price');
        $site->create('guide', '333,000円');

        // 描画の側が壊れて、下書きの金額が公開ページに出た状態を作る
        view()->composer('layouts.public', static fn ($view) => $view->with('metaDescription', '333,000円'));
        view()->composer('layouts.imported', static fn ($view) => $view->with('metaDescription', '333,000円'));

        $this->assertSame(1, Artisan::call('agentcms:static-export', $this->arguments(['price'])));
        $this->assertStringContainsString('公開前のページ', Artisan::output());
        $this->assertStringNotContainsString('333,000円', Artisan::output());
        $this->assertSame([], glob($this->out.'/*'));
    }

    public function test_the_server_rendered_page_is_unchanged_by_an_export(): void
    {
        $site = new StaticSampleSite;
        $site->create('price', '298,000円');
        $site->publish('price');

        $before = $this->get('/price')->assertOk()->getContent();
        $this->export(['price']);

        $this->assertSame($before, $this->get('/price')->assertOk()->getContent());
    }

    public function test_publish_refuses_a_key_inside_the_site_folder_and_missing_settings(): void
    {
        $site = new StaticSampleSite;
        $site->create('price', '298,000円');
        $site->publish('price');
        $dir = $this->export(['price'])->dir;

        $this->assertSame(1, Artisan::call('agentcms:static-publish', ['dir' => $dir]));
        $this->assertStringContainsString('AGENTCMS_STATIC_SFTP_', Artisan::output());

        config()->set('agentcms.static.sftp.key_path', base_path('composer.json'));
        $this->assertSame(1, Artisan::call('agentcms:static-publish', ['dir' => $dir]));
        $this->assertStringContainsString('フォルダの外', Artisan::output());

        config()->set('agentcms.static.sftp', [...config('agentcms.static.sftp'), 'key_path' => $this->out.'/key', 'agent_socket' => $this->out.'/agent.sock']);
        $this->assertSame(1, Artisan::call('agentcms:static-publish', ['dir' => $dir]));
        $this->assertStringContainsString('どちらか1つ', Artisan::output());
    }

    public function test_the_key_file_contents_are_searched_for(): void
    {
        $key = $this->out.'-key';
        $line = str_repeat('Ab3', 20);
        file_put_contents($key, "-----見出し-----\n{$line}\n"); // 偽の鍵。本物の見出しは書かない
        config()->set('agentcms.static.sftp.key_path', $key);

        try {
            $found = LeakScan::needles(['a.png' => "\x00{$line}\x00"], app(ForbiddenTexts::class)->secrets());
            $this->assertSame(['鍵ファイルの中身: a.png'], $found);
        } finally {
            unlink($key);
        }
    }

    /** @param list<string> $slugs */
    private function export(array $slugs): StaticPackage
    {
        $this->assertSame(0, Artisan::call('agentcms:static-export', $this->arguments($slugs)), Artisan::output());
        $dirs = glob($this->out.'/*') ?: [];
        $this->assertCount(1, $dirs);

        return StaticPackage::open($dirs[0]);
    }

    /**
     * @param  list<string>  $slugs
     * @return array<string, mixed>
     */
    private function arguments(array $slugs): array
    {
        return ['--page' => $slugs, '--public-url' => 'https://example.com', '--out' => $this->out];
    }
}
