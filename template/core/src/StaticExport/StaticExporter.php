<?php

declare(strict_types=1);

namespace AgentCms\Core\StaticExport;

/**
 * 入力フォルダ → 静的ファイル一式 + `manifest.json`。
 *
 * **Laravel も DB も使わない。** 入力と出力の約束（`docs/STATIC_EXPORT.md`）だけで
 * 外とつながるので、ここだけを別の言語で作り直せる。
 */
final class StaticExporter
{
    public function export(string $inputDir, string $outputDir): StaticPackage
    {
        $input = StaticExportInput::read($inputDir);
        $rewriter = new ReferenceRewriter($input);
        $files = [];

        foreach ($input->pages as ['path' => $path, 'source' => $source]) {
            $html = is_file($inputDir.'/'.$source) ? file_get_contents($inputDir.'/'.$source) : false;

            if ($html === false || $html === '') {
                throw new StaticExportFailed("ページの HTML がありません: {$path}");
            }

            $files[ltrim($path, '/').'/index.html'] = $rewriter->html($html, $path);
        }

        $files += $rewriter->assets();
        $files += ServerRules::for($input->server, array_keys($files));
        $leaks = LeakScan::patterns($files);

        if ($leaks !== []) {
            throw new StaticExportFailed('出してはいけないものが入っています（'.implode(' / ', $leaks).'）');
        }

        return StaticPackage::write($outputDir, $input, $files, $rewriter->missingPages());
    }
}
