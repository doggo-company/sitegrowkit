<?php

declare(strict_types=1);

namespace AgentCms\Core\StaticPublish;

use AgentCms\Core\StaticExport\StaticPackage;
use AgentCms\Core\StaticExport\StaticPath;

/**
 * (イ) 公開フォルダを切り替えられないサーバー向け。画像・CSS → HTML → 削除 の順に置く。
 *
 * どの時点で切れても、公開中の全ページは開く（HTML が指す物は必ず先に在り、消すのは最後）。
 * **ページ同士の新旧は揃わない。** HTML を置き換えている間に切れると、
 * 送り直すまで新しいページと古いページが並ぶ。
 *
 * 前の版の画像・CSS は、次の公開まで残す。置き換えの直前に HTML を受け取った訪問者が取りに来る。
 *
 * 置いた物の一覧（inventory）を公開フォルダの**外**に持ち、消すのはその一覧にある物だけ。
 * 一覧は 1 つの公開フォルダの物なので、`public_dir` も書いておき、違えば何もせずに止まる。
 */
final class InPlacePublisher
{
    public const INVENTORY = '.sitegrowkit-static/inventory.json';

    private const FORMAT = 'sitegrowkit.static-inventory/1';

    public function __construct(private readonly RemoteFiles $remote, private readonly string $publicDir)
    {
        StaticPath::assertSafe($publicDir);
    }

    public function publish(StaticPackage $package, bool $overwriteUnknown = false): PublishResult
    {
        ['paths' => $placed, 'live' => $live] = $this->inventory();
        // 中身がたまたま同じ、元からあるファイルは一覧に載せない。載せると、後で自分の物として消してしまう
        $new = array_values(array_diff(
            array_column($package->files, 'path'),
            $overwriteUnknown ? [] : $this->unknownButIdentical($package, $placed),
        ));

        // 送る前に「置くかもしれない物」を足す。切れても、次回の掃除から漏れない
        $possible = array_values(array_unique([...$placed, ...$new]));
        $this->saveInventory($possible, $live);

        $sent = 0;
        foreach (['config', 'asset', 'page'] as $kind) {
            if ($kind === 'page' && array_diff($new, $live) !== []) {
                // ここから新しい HTML が見え始める。途中で切れて別の版を送っても、この版の画像を残す
                $this->saveInventory($possible, array_values(array_unique([...$live, ...$new])));
            }
            foreach ($package->files as $file) {
                if ($file['kind'] === $kind) {
                    $sent += VerifiedUpload::put($this->remote, $this->at($file['path']), $package->bytes($file['path'])) ? 1 : 0;
                }
            }
        }

        // 消すのも HTML が先。画像を先に消すと、まだ在る古いページの画像が欠ける
        $order = ['page' => 0, 'config' => 1, 'asset' => 2];
        $isAsset = static fn (string $path): bool => StaticPackage::kindOf($path) === 'asset';
        // 同じ版をもう一度送ったときは、残してある前の版の画像をそのまま残す
        $keep = array_filter(array_diff($live, $new) === [] && array_diff($new, $live) === [] ? $placed : $live, $isAsset);
        $old = array_diff($possible, $new, $keep);
        usort($old, static fn (string $a, string $b): int => [$order[StaticPackage::kindOf($a)], $a] <=> [$order[StaticPackage::kindOf($b)], $b]);
        foreach ($old as $path) {
            $this->remote->delete($this->at($path));
            $this->remote->delete($this->at($path).VerifiedUpload::PARTIAL_SUFFIX); // 送りかけで切れた残り
        }

        $this->saveInventory(array_values(array_unique([...$new, ...$keep])), $new);

        return new PublishResult($package->version, $sent, count($package->files) - $sent, count($old));
    }

    /**
     * 自分で置いていない同名のファイルを探す。中身が違えば止まる。
     *
     * @param  list<string>  $placed
     * @return list<string> 中身が同じだった物
     */
    private function unknownButIdentical(StaticPackage $package, array $placed): array
    {
        $identical = [];

        foreach ($package->files as ['path' => $path, 'sha256' => $sha256]) {
            if (in_array($path, $placed, true)) {
                continue;
            }

            $existing = $this->remote->read($this->at($path));

            if ($existing === null) {
                continue;
            }

            if (hash('sha256', $existing) !== $sha256) {
                throw new PublishFailed("公開先に、この仕組みで置いていないファイルがあります: {$path}（上書きしてよければ --overwrite）");
            }
            $identical[] = $path;
        }

        return $identical;
    }

    /** @return array{paths: list<string>, live: list<string>} 置いた物の全部と、最後に公開し終えた版の物 */
    private function inventory(): array
    {
        $json = $this->remote->read(self::INVENTORY);

        if ($json === null) {
            return ['paths' => [], 'live' => []];
        }

        $data = json_decode($json, true);

        if (! is_array($data) || ($data['format'] ?? null) !== self::FORMAT || ! is_array($data['paths'] ?? null)) {
            throw new PublishFailed('公開先の一覧（inventory.json）を読めません');
        }

        if (($data['publicDir'] ?? null) !== $this->publicDir) {
            throw new PublishFailed('公開フォルダ（public_dir）が、前に公開したときと違うか、記録がありません。何も変えていません。前と同じ public_dir に戻すか、別の root を指定してください');
        }

        // 公開先から読んだ物で削除先を決めるので、形を確かめてから使う
        $safe = static fn (mixed $paths): array => array_map(
            static fn (mixed $path): string => is_string($path) && StaticPath::isSafe($path)
                ? $path
                : throw new PublishFailed('公開先の一覧に使えないパスがあります'),
            is_array($paths) ? array_values($paths) : [],
        );

        return ['paths' => $safe($data['paths']), 'live' => $safe($data['live'] ?? [])];
    }

    /**
     * @param  list<string>  $paths
     * @param  list<string>  $live
     */
    private function saveInventory(array $paths, array $live): void
    {
        sort($paths, SORT_STRING);
        sort($live, SORT_STRING);
        VerifiedUpload::put($this->remote, self::INVENTORY, json_encode(
            ['format' => self::FORMAT, 'publicDir' => $this->publicDir, 'paths' => $paths, 'live' => $live],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));
    }

    private function at(string $path): string
    {
        return $this->publicDir.'/'.$path;
    }
}
