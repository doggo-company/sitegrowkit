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
 * 置いた物の一覧（inventory）を公開フォルダの**外**に持ち、消すのはその一覧にある物だけ。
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
        $placed = $this->inventory();
        $new = array_column($package->files, 'path');

        if (! $overwriteUnknown) {
            $this->refuseUnknownFiles($package, $placed);
        }

        // 送る前に「置くかもしれない物」を足す。切れても、次回の掃除から漏れない
        $possible = array_values(array_unique([...$placed, ...$new]));
        $this->saveInventory($possible);

        $sent = 0;
        foreach (['asset', 'page'] as $kind) {
            foreach ($package->files as $file) {
                if ($file['kind'] === $kind) {
                    $sent += VerifiedUpload::put($this->remote, $this->at($file['path']), $package->bytes($file['path'])) ? 1 : 0;
                }
            }
        }

        // 消すのも HTML が先。画像を先に消すと、まだ在る古いページの画像が欠ける
        $old = array_diff($possible, $new);
        usort($old, static fn (string $a, string $b): int => [str_starts_with($a, 'assets/'), $a] <=> [str_starts_with($b, 'assets/'), $b]);
        foreach ($old as $path) {
            $this->remote->delete($this->at($path));
        }

        $this->saveInventory($new);

        return new PublishResult($package->version, $sent, count($new) - $sent, count($old));
    }

    /** @param list<string> $placed */
    private function refuseUnknownFiles(StaticPackage $package, array $placed): void
    {
        foreach ($package->files as ['path' => $path, 'sha256' => $sha256]) {
            if (in_array($path, $placed, true)) {
                continue;
            }

            $existing = $this->remote->read($this->at($path));

            if ($existing !== null && hash('sha256', $existing) !== $sha256) {
                throw new PublishFailed("公開先に、この仕組みで置いていないファイルがあります: {$path}（上書きしてよければ --overwrite）");
            }
        }
    }

    /** @return list<string> */
    private function inventory(): array
    {
        $json = $this->remote->read(self::INVENTORY);

        if ($json === null) {
            return [];
        }

        $data = json_decode($json, true);

        if (! is_array($data) || ($data['format'] ?? null) !== self::FORMAT || ! is_array($data['paths'] ?? null)) {
            throw new PublishFailed('公開先の一覧（inventory.json）を読めません');
        }

        // 公開先から読んだ物で削除先を決めるので、形を確かめてから使う
        return array_map(
            static fn (mixed $path): string => is_string($path) && StaticPath::isSafe($path)
                ? $path
                : throw new PublishFailed('公開先の一覧に使えないパスがあります'),
            array_values($data['paths']),
        );
    }

    /** @param list<string> $paths */
    private function saveInventory(array $paths): void
    {
        sort($paths, SORT_STRING);
        VerifiedUpload::put($this->remote, self::INVENTORY, json_encode(
            ['format' => self::FORMAT, 'paths' => $paths],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));
    }

    private function at(string $path): string
    {
        return $this->publicDir.'/'.$path;
    }
}
