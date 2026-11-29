<?php

declare(strict_types=1);

namespace Tests\Feature;

use AgentCms\Core\Application\OperationContext;
use AgentCms\Core\Application\Pages\CreatePage;
use AgentCms\Core\Application\Pages\PatchPageDocument;
use AgentCms\Core\Pages\Page;
use AgentCms\Core\Pages\PageVersion;
use AgentCms\Core\Settings\SettingsStore;
use App\Models\User;
use App\Support\Role;
use Database\Seeders\MenuSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * ページの「タイトル」が何に出るのかを、入力欄のすぐ下で言う（初回セットアップの試し 2026-11-29）。
 *
 * 見本のページでタイトルを変えたら、本文の見出しは変わらずタブの名前だけが変わり、
 * ページビルダーに慣れた人が迷った。ただし見本以外のページでは、タイトルは
 * ページの上の帯（`doc-band`）にも大きく出る。**どちらかに決め打ちで書くと、片方で嘘になる。**
 * だから設定画面は、公開ページと同じ判定（`bandFor()`）で出し分ける。
 */
final class PageTitleHelpTest extends TestCase
{
    use RefreshDatabase;

    public function test_帯に出るページでは帯に出ると言う(): void
    {
        $owner = $this->owner();
        $this->siteFrame($owner);
        $page = $this->makePage($owner, 'about', '私たちについて');
        $section = $this->addSection($owner, $page);
        $this->insert($owner, $page, $section, ['type' => 'heading', 'props' => ['text' => 'つくり手の紹介', 'level' => 1]]);

        // 前提: 公開ページの描画と同じ Canvas に、実際に帯が出ている
        $canvas = (string) $this->actingAs($owner)->get("/admin/pages/{$page->id}/preview?canvas=1")->assertOk()->getContent();
        $this->assertStringContainsString('<p class="doc-band__title">私たちについて</p>', $canvas);

        $this->actingAs($owner)->get("/admin/pages/{$page->id}/edit")
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('titleInBand', true));
    }

    public function test_先頭の見出しがタイトルと同じなら帯に出ないと判定する(): void
    {
        $owner = $this->owner();
        $this->siteFrame($owner);
        $page = $this->makePage($owner, 'about', '私たちについて');
        $section = $this->addSection($owner, $page);
        $this->insert($owner, $page, $section, ['type' => 'heading', 'props' => ['text' => '私たちについて', 'level' => 1]]);

        $canvas = (string) $this->actingAs($owner)->get("/admin/pages/{$page->id}/preview?canvas=1")->assertOk()->getContent();
        $this->assertStringNotContainsString('doc-band__title', $canvas);

        $this->actingAs($owner)->get("/admin/pages/{$page->id}/edit")
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('titleInBand', false));
    }

    public function test_作成と設定の画面でタイトルの説明が入力欄に結び付いている(): void
    {
        foreach (['Create.vue', 'Edit.vue'] as $file) {
            $view = (string) File::get(base_path("resources/js/pages/admin/pages/{$file}"));

            $this->assertStringContainsString('aria-describedby="page-title-help"', $view, $file);
            $this->assertStringContainsString('id="page-title-help"', $view, $file);
            $this->assertStringContainsString('ブラウザのタブと検索結果', $view, $file);
        }

        // 設定画面は帯に出るかで文を変える（決め打ちの 1 文に戻さない）
        $edit = (string) File::get(base_path('resources/js/pages/admin/pages/Edit.vue'));
        $this->assertStringContainsString('props.titleInBand', $edit);
    }

    private function owner(): User
    {
        return User::factory()->create(['role' => Role::Owner->value, 'email_verified_at' => now()]);
    }

    /** 業種を選んでサイトの枠（帯を出す枠）に載せる。UxWalkRound16Test と同じ用意 */
    private function siteFrame(User $owner): void
    {
        $this->seed(MenuSeeder::class);
        $this->actingAs($owner)->post('/admin/industry', ['industry' => 'sakka'])->assertRedirect();
        app(SettingsStore::class)->put(['site_name' => '器の工房 つちと', 'tagline' => '土と火でつくる、毎日の器']);
        $this->app?->forgetScopedInstances();
    }

    private function context(User $user): OperationContext
    {
        return OperationContext::admin($user->id, $user->email);
    }

    private function makePage(User $owner, string $slug, string $title): Page
    {
        $result = app(CreatePage::class)->execute(['title' => $title, 'slug' => $slug], $this->context($owner));
        $this->assertTrue($result->isSuccess(), (string) $result->message);

        return Page::query()->findOrFail($result->data['page']['id']);
    }

    private function addSection(User $owner, Page $page): string
    {
        /** @var array<string, mixed> $document */
        $document = PageVersion::query()->findOrFail($page->refresh()->draft_version_id)->document;
        $result = app(PatchPageDocument::class)->execute($page->id, [
            'operation' => 'component.insert',
            'parent' => (string) $document['root']['id'],
            'component' => ['type' => 'section', 'children' => []],
        ], $this->context($owner));
        $this->assertTrue($result->isSuccess(), (string) json_encode($result->errors));

        $children = $result->data['document']['root']['children'];

        return (string) end($children)['id'];
    }

    /** @param  array<string, mixed>  $component */
    private function insert(User $owner, Page $page, string $parent, array $component): void
    {
        $result = app(PatchPageDocument::class)->execute($page->id, [
            'operation' => 'component.insert',
            'parent' => $parent,
            'component' => $component,
        ], $this->context($owner));
        $this->assertTrue($result->isSuccess(), (string) json_encode($result->errors));
    }
}
