<?php

declare(strict_types=1);

namespace Tests\Support;

use AgentCms\Core\Application\OperationContext;
use AgentCms\Core\Application\Pages\CreatePage;
use AgentCms\Core\Application\Pages\PatchPageDocument;
use AgentCms\Core\Application\Pages\PublishPage;
use AgentCms\Core\Application\Pages\UpdatePageMetadata;
use AgentCms\Core\Application\Result;
use AgentCms\Core\Application\Settings\UpdateSettings;
use AgentCms\Core\Pages\Page;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Models\Media;

/**
 * 静的書き出しの見本サイト。**名前・金額はすべて架空**で、実在のものではない。
 *
 * 料金は 3 ページに出す。1 ページだけでは「ページ同士で新旧が混ざる」を作れない。
 */
final class StaticSampleSite
{
    public const NAME = '見本サービス（架空）';

    public const PAGES = ['price' => '料金', 'guide' => 'ご利用案内', 'campaign' => 'キャンペーン'];

    private readonly OperationContext $context;

    /** @var array<string, array{page: int, table: string, image: string}> */
    private array $nodes = [];

    public function __construct()
    {
        $this->context = OperationContext::admin((int) User::factory()->create()->getKey(), 'static-sample');
        $this->ok(app(UpdateSettings::class)->execute(['site_name' => self::NAME], $this->context, partial: true));
    }

    public static function rows(string $price): string
    {
        return "基本プラン（見本）｜{$price}\n追加プラン（見本）｜別途お見積り";
    }

    public static function imagePath(string $price): string
    {
        return 'media/sample-'.substr(hash('sha256', $price), 0, 12).'.png';
    }

    public function create(string $slug, string $price): Page
    {
        $title = self::PAGES[$slug] ?? $slug;
        $result = $this->ok(app(CreatePage::class)->execute(['title' => $title, 'slug' => $slug], $this->context));
        $page = Page::query()->where('slug', $slug)->firstOrFail();
        // 実在のサーバーでも試すので、見本を検索に出さない
        $this->ok(app(UpdatePageMetadata::class)->execute($page->id, ['seo' => ['noindex' => true]], $this->context));
        $root = (string) $page->draftVersion?->document['root']['id'];

        $section = $this->insert($page, $root, ['type' => 'section', 'children' => []]);
        $this->insert($page, $section, ['type' => 'heading', 'props' => ['text' => "{$title}のご案内", 'level' => 2]]);
        $this->nodes[$slug] = [
            'page' => $page->id,
            'table' => $this->insert($page, $section, ['type' => 'menutable', 'props' => ['items' => self::rows($price)]]),
            'image' => $this->insert($page, $section, ['type' => 'image', 'props' => ['mediaId' => $this->image($price), 'alt' => '料金表の画像（見本）']]),
        ];

        return $page;
    }

    /** 下書きだけを変える。公開は `publish()` */
    public function draftPrice(string $slug, string $price): void
    {
        $node = $this->nodes[$slug];
        foreach (['table' => ['items' => self::rows($price)], 'image' => ['mediaId' => $this->image($price)]] as $key => $props) {
            $this->ok(app(PatchPageDocument::class)->execute($node['page'], [
                'operation' => 'component.update', 'target' => $node[$key], 'changes' => ['props' => $props],
            ], $this->context));
        }
    }

    public function publish(string $slug, ?string $at = null): void
    {
        $this->ok(app(PublishPage::class)->execute($this->nodes[$slug]['page'], $this->context, $at));
    }

    /** 金額ごとに中身の違う画像（圧縮の効かない点の並び）を、メディアに登録する */
    private function image(string $price): int
    {
        $canvas = imagecreatetruecolor(160, 120);
        mt_srand(crc32($price));
        for ($x = 0; $x < 160; $x++) {
            for ($y = 0; $y < 120; $y++) {
                imagesetpixel($canvas, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        ob_start();
        imagepng($canvas);
        $bytes = (string) ob_get_clean();
        $path = self::imagePath($price);
        Storage::disk('public')->put($path, $bytes);

        return (int) Media::query()->create([
            'name' => '見本の料金表', 'path' => $path, 'original_name' => 'sample.png', 'mime' => 'image/png',
            'size' => strlen($bytes), 'width' => 160, 'height' => 120, 'has_webp' => false, 'alt' => '見本',
        ])->getKey();
    }

    /** @param array<string, mixed> $component */
    private function insert(Page $page, string $parent, array $component): string
    {
        $result = $this->ok(app(PatchPageDocument::class)->execute($page->id, [
            'operation' => 'component.insert', 'parent' => $parent, 'component' => $component,
        ], $this->context));

        return $this->lastId($result->data['document']['root'], $parent)
            ?? throw new \RuntimeException('置いた部品が見つかりません');
    }

    /** @param array<string, mixed> $node */
    private function lastId(array $node, string $parent): ?string
    {
        $children = $node['children'] ?? [];

        if ($node['id'] === $parent) {
            return $children === [] ? null : (string) end($children)['id'];
        }

        foreach ($children as $child) {
            if (($id = $this->lastId($child, $parent)) !== null) {
                return $id;
            }
        }

        return null;
    }

    private function ok(Result $result): Result
    {
        return $result->isSuccess()
            ? $result
            : throw new \RuntimeException('見本を作れません: '.$result->message.json_encode($result->errors, JSON_UNESCAPED_UNICODE));
    }
}
