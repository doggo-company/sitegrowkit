<?php

declare(strict_types=1);

namespace AgentCms\Core\StaticExport;

/**
 * 書き出した結果（`manifest.json` と `files/`）。約束は `docs/STATIC_EXPORT.md`。
 *
 * `manifest.json` は**最後に**書く。無ければ、その書き出しは途中で止まったものである。
 */
final readonly class StaticPackage
{
    public const FORMAT = 'sitegrowkit.static-export/2';

    /** 画像・CSS の置き場所。**ページの名前になり得ない形**にする（CMS の slug は英数字と - だけ） */
    public const ASSETS = '_assets';

    /** @param list<array{path: string, kind: string, size: int, sha256: string}> $files */
    private function __construct(public string $dir, public string $version, public array $files) {}

    /**
     * @param  array<string, string>  $files  パス => 中身
     * @param  list<string>  $missingPages
     */
    public static function write(string $dir, StaticExportInput $input, array $files, array $missingPages): self
    {
        if (is_dir($dir) && array_diff((array) scandir($dir), ['.', '..']) !== []) {
            throw new StaticExportFailed("書き出し先が空ではありません: {$dir}");
        }

        ksort($files, SORT_STRING);
        $rows = [];

        foreach ($files as $path => $bytes) {
            self::put($dir.'/files/'.StaticPath::assertSafe($path), $bytes);
            $rows[] = [
                'path' => $path,
                'kind' => self::kindOf($path),
                'size' => strlen($bytes),
                'sha256' => hash('sha256', $bytes),
            ];
        }

        $version = self::versionOf($rows);
        self::put($dir.'/manifest.json', json_encode([
            'format' => self::FORMAT,
            'version' => $version,
            'publicUrl' => $input->publicUrl,
            'renderedAt' => $input->renderedAt,
            'files' => $rows,
            'linksOutsideExport' => $missingPages,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");

        return new self($dir, $version, $rows);
    }

    /** 開くときに全ファイルを照合する。書き換わった物・足された物は送らない */
    public static function open(string $dir): self
    {
        $file = $dir.'/manifest.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        if (! is_array($data) || ($data['format'] ?? null) !== self::FORMAT || ! is_array($data['files'] ?? null)) {
            throw new StaticExportFailed('manifest.json が無いか、読めません（書き出しが途中で止まった可能性があります）');
        }

        $rows = [];
        foreach ($data['files'] as $row) {
            $path = StaticPath::assertSafe(is_array($row) && is_string($row['path'] ?? null) ? $row['path'] : '');
            $full = $dir.'/files/'.$path;
            $actual = is_file($full) && ! is_link($full) ? (string) hash_file('sha256', $full) : '';

            if ($actual === '' || $actual !== ($row['sha256'] ?? null) || filesize($full) !== ($row['size'] ?? null)) {
                throw new StaticExportFailed("manifest.json と中身が違います: {$path}");
            }

            $rows[] = [
                'path' => $path,
                'kind' => self::kindOf($path),
                'size' => (int) filesize($full),
                'sha256' => $actual,
            ];
        }

        $version = self::versionOf($rows);

        if ($rows === [] || $version !== ($data['version'] ?? null)) {
            throw new StaticExportFailed('manifest.json の版が中身と合いません');
        }

        return new self($dir, $version, $rows);
    }

    public function bytes(string $path): string
    {
        $bytes = file_get_contents($this->dir.'/files/'.StaticPath::assertSafe($path));

        return $bytes !== false ? $bytes : throw new StaticExportFailed("読めません: {$path}");
    }

    /** @return array<string, string> パス => 中身 */
    public function contents(): array
    {
        $paths = array_column($this->files, 'path');

        return array_combine($paths, array_map($this->bytes(...), $paths));
    }

    /**
     * 版は中身だけで決まる。同じ内容なら同じ版になり、途中で切れた送信をそのまま続けられる。
     *
     * @param  list<array{path: string, kind: string, size: int, sha256: string}>  $rows
     */
    private static function versionOf(array $rows): string
    {
        $lines = array_map(static fn (array $r): string => $r['sha256'].'  '.$r['path'], $rows);
        sort($lines, SORT_STRING);

        return substr(hash('sha256', implode("\n", $lines)), 0, 16);
    }

    /** @return 'config'|'asset'|'page' */
    public static function kindOf(string $path): string
    {
        return match (true) {
            basename($path) === '.htaccess' => 'config',
            str_starts_with($path, self::ASSETS.'/') => 'asset',
            default => 'page',
        };
    }

    private static function put(string $file, string $bytes): void
    {
        $dir = dirname($file);

        if ((! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) || file_put_contents($file, $bytes) !== strlen($bytes)) {
            throw new StaticExportFailed("書けません: {$file}");
        }
    }
}
