<?php

declare(strict_types=1);

namespace App\Console\Commands;

use AgentCms\Core\StaticExport\LeakScan;
use AgentCms\Core\StaticExport\StaticExporter;
use AgentCms\Core\StaticExport\StaticExportFailed;
use App\Support\StaticExport\ForbiddenTexts;
use App\Support\StaticExport\PublishedPageCollector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * 公開中の固定ページを静的ファイルとして書き出す（試作）。約束は `docs/STATIC_EXPORT.md`。
 *
 * 公開先には触らない。送るのは `agentcms:static-publish`。
 */
final class StaticExportCommand extends Command
{
    protected $signature = 'agentcms:static-export
        {--page=* : 書き出す固定ページの slug（例: --page=price）。複数可}
        {--public-url= : 公開先の住所（例: https://example.com・サブフォルダなら https://example.com/school）。省略時は AGENTCMS_STATIC_PUBLIC_URL}
        {--server= : 公開先に合わせた .htaccess を足す（xserver だけ）。省略時は AGENTCMS_STATIC_SERVER}
        {--out= : 書き出し先。この下に版の名前のフォルダを作る}';

    protected $description = 'Export published pages as static files with a manifest (no upload)';

    public function handle(PublishedPageCollector $collector, StaticExporter $exporter, ForbiddenTexts $forbidden): int
    {
        /** @var list<string> $slugs */
        $slugs = $this->option('page');
        $publicUrl = rtrim($this->text('public-url') ?? (string) config('agentcms.static.public_url'), '/');
        $out = rtrim($this->text('out') ?? storage_path('app/private/static-export'), '/');
        $work = $out.'/.work-'.bin2hex(random_bytes(6));

        if ($slugs === []) {
            $this->components->error('書き出すページを --page=<slug> で指定してください');

            return self::FAILURE;
        }

        try {
            $collector->collect($slugs, $publicUrl, $work.'/input', $this->text('server') ?? (string) config('agentcms.static.server'));
            $package = $exporter->export($work.'/input', $work.'/output');
            $contents = $package->contents();
            $leaks = [
                ...LeakScan::needles($contents, $forbidden->secrets()),
                ...LeakScan::needles(array_filter($contents, static fn (string $p): bool => str_ends_with($p, '.html'), ARRAY_FILTER_USE_KEY), $forbidden->unpublished()),
            ];

            if ($leaks !== []) {
                throw new StaticExportFailed('出してはいけないものが入っています（'.implode(' / ', $leaks).'）');
            }

            // 検査を通った物だけが版の名前を持つ
            $final = $out.'/'.$package->version;
            File::deleteDirectory($final);
            if (! rename($work.'/output', $final)) {
                throw new StaticExportFailed('書き出し先へ移せませんでした');
            }
        } catch (StaticExportFailed $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        } finally {
            File::deleteDirectory($work);
        }

        $this->components->info(sprintf('書き出しました（版 %s・%d ファイル）', $package->version, count($package->files)));
        $this->line($final);

        /** @var array{linksOutsideExport: list<string>} $manifest */
        $manifest = json_decode((string) file_get_contents($final.'/manifest.json'), true);
        if ($manifest['linksOutsideExport'] !== []) {
            $this->components->warn('書き出しに含まれないページへのリンクがあります: '.implode(', ', $manifest['linksOutsideExport']));
        }

        return self::SUCCESS;
    }

    private function text(string $option): ?string
    {
        $value = $this->option($option);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
