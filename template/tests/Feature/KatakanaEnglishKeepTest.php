<?php

declare(strict_types=1);

namespace Tests\Feature;

use AgentCms\Core\Pages\Reading\TitleReading;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 良かった URL の候補を、辞書の更新で遠い言葉に変えない（Issue #49）。
 *
 * JMdict の 2026-12-29 の版で表を作り直したとき、シールが seal-fur（スキーの裏に張る毛皮）、
 * ロケーションが location-shooting になった。語の一覧は `tests/fixtures/katakana-english-keep.json` に置き、
 * 表を作る `scripts/build-katakana-english.py` も同じ一覧を見て、変わるなら書き出さずに止まる。
 */
final class KatakanaEnglishKeepTest extends TestCase
{
    /** @return array<string, string> */
    private function keep(): array
    {
        /** @var array<string, string> $keep */
        $keep = json_decode((string) File::get(base_path('tests/fixtures/katakana-english-keep.json')), true);

        return $keep;
    }

    public function test_よく使う語の候補は決めた英語のまま(): void
    {
        $lines = explode("\n", trim((string) gzdecode((string) File::get(base_path('core/resources/reading/katakana-english.tsv.gz')))));
        $table = [];

        foreach ($lines as $line) {
            [$word, $english] = explode("\t", $line);
            $table[$word] = $english;
        }

        $this->assertGreaterThanOrEqual(100, count($this->keep()));

        $moved = [];

        foreach ($this->keep() as $word => $english) {
            if (($table[$word] ?? null) !== $english) {
                $moved[$word] = [$english, $table[$word] ?? null];
            }
        }

        $this->assertSame([], $moved);
    }

    /** @return array<string, array{string, string}> */
    public static function titles(): array
    {
        return [
            'シール' => ['シール', 'seal'],
            'スタイリスト' => ['スタイリスト', 'stylist'],
            'ロケーション' => ['ロケーション', 'location'],
            'マニアック' => ['マニアック', 'maniac'],
            'グラッセ' => ['グラッセ', 'glace'],
            'デザイン' => ['デザイン', 'design'],
            'チーム' => ['チーム', 'team'],
            'チケット' => ['チケット', 'ticket'],
            'デザート' => ['デザート', 'dessert'],
            'レシピ' => ['レシピ', 'recipe'],
            'エステ' => ['エステ', 'esthetic'],
        ];
    }

    #[DataProvider('titles')]
    public function test_題だけでも同じ候補になる(string $title, string $expected): void
    {
        $this->assertSame($expected, TitleReading::slug($title));
    }
}
