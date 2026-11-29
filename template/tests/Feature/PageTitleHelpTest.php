<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * ページの「タイトル」が何に出るのかを、入力欄のすぐ下で言う（初回セットアップの試し 2026-11-29）。
 *
 * 見本のページでタイトルを変えたら、本文の見出しは変わらずタブの名前だけが変わり、
 * ページビルダーに慣れた人が迷った。作成・設定の両方の画面で、説明が入力欄に
 * 結び付いている（読み上げでも届く）ことを固定する。
 */
final class PageTitleHelpTest extends TestCase
{
    public function test_作成と設定の画面でタイトルの説明が入力欄に結び付いている(): void
    {
        foreach (['Create.vue', 'Edit.vue'] as $file) {
            $view = (string) File::get(base_path("resources/js/pages/admin/pages/{$file}"));

            $this->assertStringContainsString('aria-describedby="page-title-help"', $view, $file);
            $this->assertStringContainsString('id="page-title-help"', $view, $file);
            $this->assertStringContainsString('ブラウザのタブと検索結果に出る名前です。', $view, $file);
        }
    }
}
