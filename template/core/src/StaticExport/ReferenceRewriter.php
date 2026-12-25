<?php

declare(strict_types=1);

namespace AgentCms\Core\StaticExport;

/**
 * HTML / CSS の参照を、書き出した先のファイル名へ付け替える。
 *
 * ## 画像と CSS の名前は中身の hash にする
 *
 * 順送りの公開では、新しい画像と古い HTML が同時に置かれる時間がある。
 * 同じ名前で上書きすると、**古い HTML に新しい画像が混ざる**。中身が違えば名前も違う形なら、
 * 古い HTML は古い画像を、新しい HTML は新しい画像を指し続ける。
 *
 * 触るのは参照の値だけで、それ以外の byte は変えない（Preserve First）。
 */
final class ReferenceRewriter
{
    private const ASSET_EXTENSIONS = [
        'css', 'js', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'ico', 'woff', 'woff2', 'ttf', 'otf',
    ];

    /** @var array<string, string> 出力パス => 中身 */
    private array $assets = [];

    /** @var array<string, string|null> 元の実ファイル => 出力パス（null は処理中） */
    private array $done = [];

    /** @var array<string, true> */
    private array $missingPages = [];

    /** @var array<string, true> */
    private readonly array $pagePaths;

    public function __construct(private readonly StaticExportInput $input)
    {
        $this->pagePaths = array_fill_keys(array_column($input->pages, 'path'), true);
    }

    /** @return array<string, string> */
    public function assets(): array
    {
        return $this->assets;
    }

    /** @return list<string> 書き出しに含まれないページへのリンク */
    public function missingPages(): array
    {
        return array_keys($this->missingPages);
    }

    public function html(string $html, string $pagePath): string
    {
        $html = $this->replaceInternalOrigins($html);

        $html = self::replace(
            '#(<style\b[^>]*>)(.*?)(</style>)#is',
            fn (array $m): string => $m[1].$this->cssReferences($m[2], $pagePath).$m[3],
            $html,
        );

        return self::replace(
            '#<([a-zA-Z][a-zA-Z0-9-]*)\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*+)>#',
            fn (array $m): string => '<'.$m[1].$this->attributes(strtolower($m[1]), $m[2], $pagePath).'>',
            $html,
        );
    }

    private function attributes(string $tag, string $attributes, string $pagePath): string
    {
        if ($tag === 'form') {
            // 送り先のサーバー処理が静的な公開先には無い。黙って動かないフォームを出さない
            throw new StaticExportFailed("{$pagePath} にフォームがあります。静的な書き出しではフォームを使えません");
        }

        return self::replace(
            '#(\s)(src|href|srcset|imagesrcset|poster|content|style)(\s*=\s*)("|\')(.*?)\4#is',
            function (array $m) use ($tag, $pagePath): string {
                $name = strtolower($m[2]);
                $value = html_entity_decode($m[5], ENT_QUOTES | ENT_HTML5, 'UTF-8');

                $new = match (true) {
                    $name === 'style' => $this->cssReferences($value, $pagePath),
                    $name === 'srcset', $name === 'imagesrcset' => $this->srcset($value, $pagePath),
                    $name === 'content' => $tag === 'meta' ? $this->metaContent($value, $pagePath) : $value,
                    $tag === 'a' || $tag === 'area' => $this->link($value, $pagePath),
                    default => $this->reference($value, $pagePath),
                };

                return $new === $value
                    ? $m[0]
                    : $m[1].$m[2].$m[3].$m[4].htmlspecialchars($new, ENT_QUOTES | ENT_HTML5, 'UTF-8').$m[4];
            },
            $attributes,
        );
    }

    private function srcset(string $value, string $base): string
    {
        if (str_contains($value, 'data:')) {
            return $value; // data: は , を含み、分けられない
        }

        $candidates = array_map(function (string $candidate) use ($base): string {
            $parts = preg_split('/\s+/', trim($candidate), 2) ?: [''];
            $parts[0] = $this->reference($parts[0], $base);

            return implode(' ', $parts);
        }, explode(',', $value));

        return implode(', ', $candidates);
    }

    /** og:image など。画像の URL のときだけ付け替え、SNS が読めるよう絶対 URL のままにする */
    private function metaContent(string $value, string $base): string
    {
        if (! str_starts_with($value, $this->input->publicUrl.'/')) {
            return $value;
        }

        $path = $this->localPath($value, $base);

        return $path !== null && self::isAsset($path) ? $this->input->publicUrl.$this->asset($path, $base) : $value;
    }

    private function link(string $value, string $base): string
    {
        $path = $this->localPath($value, $base);

        if ($path === null) {
            return $value;
        }

        if (self::isAsset($path) && $this->locate($path) !== null) {
            return $this->input->basePath.$this->asset($path, $base).self::fragment($value);
        }

        $page = $path === '/' ? '/' : rtrim($path, '/');
        if (! isset($this->pagePaths[$page])) {
            $this->missingPages[$page] = true;
        }

        return $this->underBase($value);
    }

    private function reference(string $value, string $base): string
    {
        $path = $this->localPath($value, $base);

        // canonical のような、ファイルではない参照はそのまま
        return $path === null || ! self::isAsset($path) ? $this->underBase($value) : $this->input->basePath.$this->asset($path, $base).self::fragment($value);
    }

    /** ルート起点の参照を、公開先のサブフォルダの下へ移す */
    private function underBase(string $value): string
    {
        return str_starts_with($value, '/') && ! str_starts_with($value, '//') ? $this->input->basePath.$value : $value;
    }

    private function cssReferences(string $css, string $base): string
    {
        $css = self::replace(
            '#url\(\s*(["\']?)([^"\')]+)\1\s*\)#i',
            fn (array $m): string => 'url('.$m[1].$this->reference(trim($m[2]), $base).$m[1].')',
            $css,
        );

        return self::replace(
            '#(@import\s+)(["\'])([^"\']+)\2#i',
            fn (array $m): string => $m[1].$m[2].$this->reference($m[3], $base).$m[2],
            $css,
        );
    }

    /** 参照されたファイルを書き出しへ加え、新しい URL（ルート起点）を返す */
    private function asset(string $urlPath, string $referrer): string
    {
        $file = $this->locate($urlPath);

        if ($file === null) {
            throw new StaticExportFailed("{$referrer} が参照するファイルが見つかりません: {$urlPath}");
        }

        if (array_key_exists($file, $this->done)) {
            return '/'.($this->done[$file] ?? throw new StaticExportFailed("CSS の読み込みが輪になっています: {$urlPath}"));
        }

        $this->done[$file] = null;
        $bytes = file_get_contents($file);

        if ($bytes === false) {
            throw new StaticExportFailed("ファイルを読めません: {$urlPath}");
        }

        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));

        if ($extension === 'css') {
            $bytes = $this->cssReferences($this->replaceInternalOrigins($bytes), $urlPath);
        } elseif ($extension === 'js' && preg_match('#(?:^|[;\s])import\s*[("\'{*]|\bfrom\s*["\']#', $bytes) === 1) {
            // 名前を変えるので、別ファイルを読む JS は壊れる。黙って壊さず止める
            throw new StaticExportFailed("import を使う JS は書き出せません: {$urlPath}");
        }

        $output = StaticPackage::ASSETS.'/'.substr(hash('sha256', $bytes), 0, 32).'.'.$extension;
        $this->assets[$output] = $bytes;

        return '/'.($this->done[$file] = $output);
    }

    /** URL のパスから実ファイルを引く。**置き場所の外（symlink の先を含む）は無いものとして扱う** */
    private function locate(string $urlPath): ?string
    {
        foreach ($this->input->assetRoots as $root) {
            if (! str_starts_with($urlPath, $root['urlPrefix'])) {
                continue;
            }

            $real = realpath($root['dir'].'/'.substr($urlPath, strlen($root['urlPrefix'])));

            return $real !== false && is_file($real) && str_starts_with($real, $root['dir'].DIRECTORY_SEPARATOR)
                && self::isAsset($real) ? $real : null;
        }

        return null;
    }

    /** 自サイト内の参照なら、`/` 始まりのパス（query と fragment なし）。それ以外は null */
    private function localPath(string $value, string $base): ?string
    {
        $value = trim($value);
        $origin = $this->input->publicUrl;

        if ($value === $origin || str_starts_with($value, $origin.'/')) {
            $value = substr($value, strlen($origin)) ?: '/';
        } elseif ($value === '' || $value[0] === '#' || str_starts_with($value, '//')
            || preg_match('#\A[a-z][a-z0-9+.\-]*:#i', $value) === 1) {
            return null;
        }

        $path = rawurldecode(preg_split('/[?#]/', $value, 2)[0] ?? '');

        if ($path === '' || $path[0] !== '/') {
            $path = substr($base, 0, (int) strrpos($base, '/') + 1).$path;
        }

        $out = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($out);
            } elseif ($segment !== '' && $segment !== '.') {
                $out[] = $segment;
            }
        }

        return '/'.implode('/', $out);
    }

    /** 親機の住所を公開先の住所へ直す（本文に絶対 URL で書かれたリンク・JSON-LD の中も） */
    private function replaceInternalOrigins(string $text): string
    {
        if ($this->input->internalOrigins === []) {
            return $text;
        }

        // 1 回で全部を置き換える。順に置き換えると、直した後の住所がもう一度当たってサブフォルダが重なる
        $escape = static fn (string $s): string => str_replace('/', '\/', $s);
        $pattern = fn (callable $form): string => implode('|', array_map(function (string $origin) use ($form): string {
            // 公開先の住所で、もうサブフォルダが付いている物は触らない（親機の同じ名前のページは直す）
            $done = $this->input->basePath !== '' && $origin.$this->input->basePath === $this->input->publicUrl
                ? '(?!'.preg_quote($form($this->input->basePath), '#').'(?![A-Za-z0-9_\-.]))' : '';

            return preg_quote($form($origin), '#').'(?![:.\-]?[A-Za-z0-9])'.$done;
        }, $this->input->internalOrigins));
        $escaped = $pattern($escape);
        $plain = $pattern(static fn (string $s): string => $s);

        return self::replace(
            "#({$escaped})|(?:{$plain})#i",
            fn (array $m): string => ($m[1] ?? '') !== '' ? $escape($this->input->publicUrl) : $this->input->publicUrl,
            $text,
        );
    }

    private static function isAsset(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::ASSET_EXTENSIONS, true);
    }

    private static function fragment(string $value): string
    {
        $at = strpos($value, '#');

        return $at === false ? '' : substr($value, $at);
    }

    /** @param callable(array<string>): string $callback */
    private static function replace(string $pattern, callable $callback, string $text): string
    {
        return preg_replace_callback($pattern, $callback, $text)
            ?? throw new StaticExportFailed('HTML / CSS を読み取れませんでした: '.preg_last_error_msg());
    }
}
