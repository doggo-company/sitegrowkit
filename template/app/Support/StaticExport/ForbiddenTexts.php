<?php

declare(strict_types=1);

namespace App\Support\StaticExport;

use AgentCms\Core\Application\Content\ContentTypeResolver;
use AgentCms\Core\Components\ReusableComponent;
use AgentCms\Core\ContentTypes\Registration\EditorialCollections;
use AgentCms\Core\Pages\Page;
use AgentCms\Core\Settings\SettingsStore;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * 書き出しに 1 件も在ってはいけない文字を集める（下書き・予約前・鍵・親機の名前）。
 *
 * 公開の判定とは**別の道**で DB を読む。同じ判定を使い回すと、判定が壊れたときに
 * 検査も一緒に素通しする。公開中の文字と同じものは漏れではないので外す。
 */
final class ForbiddenTexts
{
    private const MIN_LENGTH = 4;

    private const MIN_SECRET_LENGTH = 8;

    public function __construct(
        private readonly ContentTypeResolver $types,
        private readonly SettingsStore $settings,
    ) {}

    /** @return list<array{label: string, value: string}> */
    public function unpublished(): array
    {
        /** @var array<string, string> $hidden 文字 => どこの物か */
        $hidden = [];
        $public = $this->texts($this->settings->all());

        foreach (Page::query()->with(['draftVersion', 'publishedVersion'])->lazyById() as $page) {
            $published = $this->texts([$page->title, $page->seo, $page->publishedVersion?->document]);
            $label = "公開前のページ（id {$page->id}）";

            if ($page->isPublicallyVisible()) {
                $public = [...$public, ...$published];
            } else {
                $hidden += array_fill_keys($published, $label);
            }

            $hidden += array_fill_keys($this->texts([$page->draftVersion?->document]), $label);
        }

        foreach (ReusableComponent::query()->lazyById() as $component) {
            $public = [...$public, ...$this->texts([$component->isActive() ? $component->publicDocument() : null])];
            $hidden += array_fill_keys($this->texts([$component->draft_document]), "公開前の部品（{$component->key}）");
        }

        foreach ($this->types->availableTypes() as $type) {
            if (! EditorialCollections::isEditorial($this->types->schema($type))) {
                continue;
            }

            $table = $this->types->newModel($type)->getTable();
            foreach (DB::table($table)->lazyById() as $row) {
                $values = (array) $row;
                $at = $values['published_at'] ?? null;
                $visible = ($values['status'] ?? null) === 'published' && ($values['trashed_at'] ?? null) === null
                    && is_string($at) && strtotime($at) <= now()->getTimestamp();
                $texts = $this->texts(Arr::except($values, ['id', 'status', 'slug', 'created_at', 'updated_at', 'published_at', 'trashed_at']));

                if ($visible) {
                    $public = [...$public, ...$texts];
                } else {
                    $hidden += array_fill_keys($texts, "公開前の{$type}（id {$values['id']}）");
                }
            }
        }

        $needles = [];
        foreach (array_diff_key($hidden, array_fill_keys($public, true)) as $value => $label) {
            $needles[] = ['label' => $label, 'value' => (string) $value];
        }

        return $needles;
    }

    /** @return list<array{label: string, value: string}> */
    public function secrets(): array
    {
        $needles = [];

        foreach (Arr::dot(config()->all()) as $key => $value) {
            $name = strtolower((string) $key);

            if (is_string($value) && strlen($value) >= self::MIN_SECRET_LENGTH && $value !== 'agentcms'
                && preg_match('/(password|passphrase|secret|token|key)$/', $name) === 1
                && preg_match('/(public|site)_?key$/', $name) !== 1) {
                $needles[] = ['label' => "設定の秘密（{$key}）", 'value' => $value];
            }
        }

        $keyPath = config('agentcms.static.sftp.key_path');
        if (is_string($keyPath) && $keyPath !== '') {
            $needles[] = ['label' => '鍵ファイルの場所', 'value' => $keyPath];

            foreach (is_file($keyPath) ? (file($keyPath, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
                if (strlen($line) >= 32 && ! str_starts_with($line, '-----')) {
                    $needles[] = ['label' => '鍵ファイルの中身', 'value' => $line];
                }
            }
        }

        $needles[] = ['label' => '親機のフォルダ', 'value' => base_path()];
        $host = gethostname();
        if (is_string($host) && strlen($host) >= self::MIN_LENGTH) {
            $needles[] = ['label' => '親機の名前', 'value' => $host];
        }

        return $needles;
    }

    /**
     * 人が書いた文字だけを、画面に出る単位に分けて取り出す。
     *
     * 料金表は「品名｜値段」を別々のセルに出し、richtext はタグで切れる。
     * 分けずに探すと、漏れていても一致しない。
     *
     * @param  array<mixed>  $source
     * @return list<string>
     */
    private function texts(array $source): array
    {
        $texts = [];

        array_walk_recursive($source, function (mixed $value, int|string $key) use (&$texts): void {
            if (! is_string($value) || in_array($key, ['id', 'type', 'key', 'instanceOf'], true)) {
                return;
            }

            $decoded = str_starts_with($value, '{') || str_starts_with($value, '[') ? json_decode($value, true) : null;
            if (is_array($decoded)) {
                $texts = [...$texts, ...$this->texts($decoded)];

                return;
            }

            foreach (preg_split('/<[^>]*>|[\r\n|｜]+/u', $value) ?: [] as $piece) {
                $piece = trim(html_entity_decode($piece, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

                // `center` や `{colors.primary}` のような設定の値は、人が書いた文字ではない
                if (mb_strlen($piece) >= self::MIN_LENGTH && preg_match('/\A(?:[a-z][a-z0-9_\-]*|\{[^}]*\})\z/', $piece) !== 1) {
                    $texts[] = $piece;
                }
            }
        });

        return $texts;
    }
}
