<?php

declare(strict_types=1);

namespace App\Support\StaticExport;

use AgentCms\Core\Pages\Page;
use AgentCms\Core\StaticExport\StaticExportFailed;
use AgentCms\Core\StaticExport\StaticExportInput;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Vite;

/**
 * 公開中のページを、書き出しの入力フォルダにする。
 *
 * **訪問者と同じ入口（HTTP kernel）から取る。** 公開の判定と描画を別に書くと、
 * 「画面では出ないのに書き出しには出る」が起きる。
 */
final class PublishedPageCollector
{
    public function __construct(private readonly Kernel $kernel) {}

    /** @param list<string> $slugs */
    public function collect(array $slugs, string $publicUrl, string $dir, string $server = ''): void
    {
        $pages = [];
        // CMS はドメインの直下で描く。サブフォルダへは書き出しの側で移す
        $origin = preg_match('#\Ahttps?://[^/\s]+#', $publicUrl, $m) === 1 ? $m[0] : $publicUrl;

        foreach (array_values(array_unique($slugs)) as $i => $slug) {
            // 固定ページだけ。/login のような 200 を返す別の画面を書き出さない
            if (! Page::query()->publiclyVisible()->where('managed_by', Page::MANAGED_BY_DOCUMENT)->where('slug', $slug)->exists()) {
                throw new StaticExportFailed("公開中の固定ページがありません: {$slug}");
            }

            $source = "pages/{$i}.html";
            $this->put("{$dir}/{$source}", $this->render($origin.'/'.$slug, $slug));
            $pages[] = ['path' => '/'.$slug, 'source' => $source];
        }

        $this->put($dir.'/input.json', json_encode([
            'format' => StaticExportInput::FORMAT,
            'publicUrl' => $publicUrl,
            'renderedAt' => now()->toIso8601String(),
            'internalOrigins' => $this->internalOrigins($publicUrl, $origin),
            'assetRoots' => [
                ['urlPrefix' => '/storage/', 'dir' => Storage::disk('public')->path('')],
                ['urlPrefix' => '/', 'dir' => public_path()],
            ],
            'pages' => $pages,
            ...($server === '' ? [] : ['server' => $server]),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function render(string $url, string $slug): string
    {
        $original = app('request');
        $session = config('session.driver');
        config()->set('session.driver', 'array'); // 書き出しのたびに session の行を増やさない

        try {
            $response = $this->kernel->handle(Request::create($url));
        } finally {
            config()->set('session.driver', $session);
            app()->instance('request', $original);
        }

        if ($response->getStatusCode() !== 200) {
            throw new StaticExportFailed("ページを描画できませんでした: {$slug}（{$response->getStatusCode()}）");
        }

        // nonce は応答ごとに変わる使い捨ての値で、静的な公開先では意味が無い。残すと、同じ内容でも毎回別の版になる
        return str_replace(' nonce="'.Vite::cspNonce().'"', '', (string) $response->getContent());
    }

    /** @return list<string> */
    private function internalOrigins(string $publicUrl, string $origin): array
    {
        // 本番は https を強制するので、公開先が http でも https の URL で描かれる
        $origins = [str_starts_with($origin, 'https:') ? 'http'.substr($origin, 5) : 'https'.substr($origin, 4)];

        if ($origin !== $publicUrl) {
            $origins[] = $origin;
        }

        foreach ([config('app.url'), config('app.asset_url'), config('filesystems.disks.public.url')] as $url) {
            if (is_string($url) && preg_match('#\Ahttps?://[^/\s]+#', $url, $m) === 1 && $m[0] !== $publicUrl) {
                $origins[] = $m[0];
            }
        }

        return array_values(array_unique($origins));
    }

    private function put(string $file, string $bytes): void
    {
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }

        if (file_put_contents($file, $bytes) !== strlen($bytes)) {
            throw new StaticExportFailed('書き出しの入力を書けませんでした');
        }
    }
}
