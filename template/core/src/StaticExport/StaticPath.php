<?php

declare(strict_types=1);

namespace AgentCms\Core\StaticExport;

/** 書き出した物の相対パス。`..` や絶対パスを、書く前・送る前・消す前に断る。`.` 始まりは `.htaccess` だけ */
final class StaticPath
{
    public static function isSafe(string $path): bool
    {
        if (preg_match('#\A[A-Za-z0-9_\-][A-Za-z0-9_\-.]*(/[A-Za-z0-9_\-][A-Za-z0-9_\-.]*)*(/\.htaccess)?\z#', $path) !== 1) {
            return false;
        }

        return ! str_contains($path, '..');
    }

    public static function assertSafe(string $path): string
    {
        if (! self::isSafe($path)) {
            throw new StaticExportFailed('使えないパスがあります: '.json_encode($path));
        }

        return $path;
    }
}
