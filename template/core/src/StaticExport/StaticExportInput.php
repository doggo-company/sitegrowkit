<?php

declare(strict_types=1);

namespace AgentCms\Core\StaticExport;

/**
 * 書き出しの入力（`input.json`）。約束は `docs/STATIC_EXPORT.md`。
 *
 * 公開済みの内容だけが入っていることは、**入力を作る側の責任**である。
 * 書き出し側は CMS も DB も知らない（別の言語に替えられるように）。
 */
final readonly class StaticExportInput
{
    public const FORMAT = 'sitegrowkit.static-input/1';

    /**
     * @param  list<string>  $internalOrigins
     * @param  list<array{urlPrefix: string, dir: string}>  $assetRoots  長い prefix が先
     * @param  list<array{path: string, source: string}>  $pages
     */
    private function __construct(
        public string $dir,
        public string $publicUrl,
        public string $renderedAt,
        public array $internalOrigins,
        public array $assetRoots,
        public array $pages,
    ) {}

    public static function read(string $dir): self
    {
        $file = $dir.'/input.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        if (! is_array($data) || ($data['format'] ?? null) !== self::FORMAT) {
            throw new StaticExportFailed('input.json が無いか、形式が '.self::FORMAT.' ではありません');
        }

        $publicUrl = self::string($data, 'publicUrl');

        // パス付きの公開先（https://example.com/school）は扱わない。参照がルート起点のため
        if (preg_match('#\Ahttps?://[A-Za-z0-9.\-]+(:\d+)?\z#', $publicUrl) !== 1) {
            throw new StaticExportFailed('publicUrl は https://example.com の形（末尾の / やパスなし）で指定してください');
        }

        $origins = [];
        foreach (self::items($data, 'internalOrigins') as $origin) {
            if (! is_string($origin) || preg_match('#\Ahttps?://[^/\s]+\z#', $origin) !== 1) {
                throw new StaticExportFailed('internalOrigins の形が正しくありません');
            }
            $origins[] = $origin;
        }

        $roots = [];
        foreach (self::items($data, 'assetRoots') as $root) {
            $row = is_array($root) ? $root : [];
            $real = realpath(self::string($row, 'dir'));

            if ($real === false) {
                continue; // 画像を 1 枚も入れていないサイトには storage 側が無い
            }
            $roots[] = ['urlPrefix' => self::string($row, 'urlPrefix'), 'dir' => $real];
        }
        usort($roots, static fn (array $a, array $b): int => strlen($b['urlPrefix']) <=> strlen($a['urlPrefix']));

        $pages = [];
        foreach (self::items($data, 'pages') as $page) {
            $row = is_array($page) ? $page : [];
            $path = self::string($row, 'path');
            StaticPath::assertSafe(ltrim($path, '/'));

            if (isset($pages[$path])) {
                throw new StaticExportFailed("同じページが 2 回あります: {$path}");
            }
            $pages[$path] = ['path' => $path, 'source' => StaticPath::assertSafe(self::string($row, 'source'))];
        }

        if ($pages === []) {
            throw new StaticExportFailed('書き出すページがありません');
        }

        return new self($dir, $publicUrl, self::string($data, 'renderedAt'), $origins, $roots, array_values($pages));
    }

    /** @param array<mixed> $data */
    private static function string(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        if (! is_string($value) || $value === '') {
            throw new StaticExportFailed("input.json の {$key} がありません");
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $data
     * @return list<mixed>
     */
    private static function items(array $data, string $key): array
    {
        $value = $data[$key] ?? [];

        if (! is_array($value)) {
            throw new StaticExportFailed("input.json の {$key} は配列にしてください");
        }

        return array_values($value);
    }
}
