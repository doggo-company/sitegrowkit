<?php

declare(strict_types=1);

namespace Tests\Feature;

use AgentCms\Core\Taxonomy\Sync\TaxonomySynchronizer;
use App\Models\User;
use App\Support\PublicationReadiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * 自前の公開ページを持つ投稿タイプ（ニュース・実績）に「公開サイトに出さない設定です」と言わない（Issue #48）。
 *
 * ニュースは `/news` に最初から出る。それなのに作成画面が「サイトには表示されません」と言い、
 * その中の「公開サイトに出せるようにする」を押すと 403 になっていた
 * （コードで管理している型なので、管理画面からは設定を変えられない）。
 */
final class NewsAlreadyPublicTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['email_verified_at' => now()]);
        app(TaxonomySynchronizer::class)->sync();
    }

    private function writeNews(): void
    {
        $this->actingAs($this->owner)
            ->post('/admin/news', ['title' => '年末年始の営業時間', 'slug' => 'new-year-hours', 'body' => '<p>本文</p>', 'status' => 'published'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();
    }

    public function test_ニュースと実績の画面では_公開サイトに出さない設定と言わない(): void
    {
        foreach (['/admin/news', '/admin/news/create', '/admin/works', '/admin/works/create'] as $path) {
            $this->actingAs($this->owner)
                ->get($path)
                ->assertInertia(fn (Assert $page) => $page->where('publicTypeDisabled', false));
        }
    }

    public function test_公開にしたニュースは設定を変えなくてもサイトに出る(): void
    {
        $this->writeNews();

        $this->get('/news')->assertOk()->assertSee('年末年始の営業時間');
        $this->get('/news/new-year-hours')->assertOk();
    }

    public function test_公開前チェックは_サイトに出ているニュースを出ていないと言わない(): void
    {
        $this->writeNews();

        $hidden = array_filter(
            app(PublicationReadiness::class)->check(),
            fn (array $finding): bool => str_contains($finding['what'], 'サイトには表示されていません'),
        );

        $this->assertSame([], $hidden);
    }

    /** 押しても断られるボタンを出さない。設定を変えられる型かどうかを画面へ渡す */
    public function test_画面には_管理画面から設定を変えられる型かどうかを渡す(): void
    {
        $this->actingAs($this->owner)->get('/admin/news/create')
            ->assertInertia(fn (Assert $page) => $page->where('publicTypeManageable', false));
        $this->actingAs($this->owner)->get('/admin/post/create')
            ->assertInertia(fn (Assert $page) => $page->where('publicTypeDisabled', true)->where('publicTypeManageable', true));
    }
}
