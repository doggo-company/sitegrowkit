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
 * 送りかけの物と、置いた物の一覧（inventory）は、公開フォルダの**外**に置く。
 * 公開フォルダの中に仮の名前で書くと、切れたときに、まだ公開していない本文が URL で読めてしまう。
 *
 * 一覧には中身の sha256 も書く。**上書き・削除するのは、一覧にあって、中身も自分が置いた時のままの物だけ。**
 * 送る前に一覧へ書くので、パスだけでは「置いた物」と「置く前に切れた所へ、人が置いた物」を分けられない。
 * 一覧は 1 つの公開フォルダの物なので、`public_dir` も書いておき、違えば何もせずに止まる。
 *
 * `Files` は、パス => 自分が置いた（置こうとした）中身の sha256。
 *
 * @phpstan-type Files array<string, list<string>>
 */
final class InPlacePublisher
{
    public const INVENTORY = '.sitegrowkit-static/inventory.json';

    private const INCOMING = '.sitegrowkit-static/incoming';

    private const FORMAT = 'sitegrowkit.static-inventory/2';

    /** パスだけの一覧。`publicDir` が無い物もある */
    private const OLD_FORMAT = 'sitegrowkit.static-inventory/1';

    public function __construct(private readonly RemoteFiles $remote, private readonly string $publicDir)
    {
        StaticPath::assertSafe($publicDir);
    }

    /**
     * @param  bool  $overwriteUnknown  自分の物ではない・自分の物か分からない、中身の違うファイルを上書き（前の形の一覧にあれば削除も）してよい
     * @param  bool  $confirmPublicDir  `public_dir` の無い前の形の一覧を、今の `public_dir` の物として引き継いでよい
     */
    public function publish(StaticPackage $package, bool $overwriteUnknown = false, bool $confirmPublicDir = false): PublishResult
    {
        ['files' => $recorded, 'live' => $live, 'oldPaths' => $oldPaths] = $this->inventory($confirmPublicDir);
        if ($oldPaths !== []) {
            $recorded = $this->identify($oldPaths, $package, $overwriteUnknown);
        }
        $mine = $this->claim($package, $recorded, $overwriteUnknown);

        if ($oldPaths !== []) {
            // 前の形では、送りかけを公開フォルダの中に書いていた。新しい形で書く前に消す（切れたら、次もここから）
            foreach ($oldPaths as $path) {
                $this->remote->delete($this->at($path).VerifiedUpload::PARTIAL_SUFFIX);
            }
        }

        // 送る前に「置くかもしれない物」を足す。切れても、次回の掃除から漏れない
        $possible = [...$recorded, ...$mine];
        $new = array_keys($mine);
        $this->saveInventory($possible, $live);

        $sent = 0;
        foreach (['config', 'asset', 'page'] as $kind) {
            if ($kind === 'page' && array_diff($new, $live) !== []) {
                // ここから新しい HTML が見え始める。途中で切れて別の版を送っても、この版の画像を残す
                $this->saveInventory($possible, array_values(array_unique([...$live, ...$new])));
            }
            foreach ($package->files as ['path' => $path, 'kind' => $of]) {
                if ($of === $kind) {
                    $sent += VerifiedUpload::put($this->remote, $this->at($path), $package->bytes($path), self::incoming($path)) ? 1 : 0;
                }
            }
        }

        // 同じ版をもう一度送ったときは、残してある前の版の画像をそのまま残す
        $same = array_diff($live, $new) === [] && array_diff($new, $live) === [];
        $isKept = static fn (string $path): bool => StaticPackage::kindOf($path) === 'asset' && ($same || in_array($path, $live, true));
        $gone = array_diff_key($recorded, array_flip(array_column($package->files, 'path')));
        $keep = array_filter($gone, $isKept, ARRAY_FILTER_USE_KEY);
        ['deleted' => $deleted, 'left' => $left] = $this->remove(array_diff_key($gone, $keep));
        $this->clearIncoming();

        $this->saveInventory([...$keep, ...array_map(static fn (array $hashes): array => array_slice($hashes, -1), $mine)], $new);

        return new PublishResult($package->version, $sent, count($package->files) - $sent, $deleted, $left === [] ? null
            : '公開した後に中身が変わっているので、消さずに残しました。要らなければ手で消してください: '.implode(', ', $left));
    }

    /**
     * 前の形の一覧（パスだけ）にある物の、今の中身を調べる。
     *
     * 自分が置いたままだと分かるのは、名前が中身の hash の物（画像・CSS）と、これから置く物と同じ中身の物だけ。
     * ほかは、人が後から直したかもしれない。黙って上書き・削除せず、何も変えずに止まる。
     *
     * @param  list<string>  $paths
     * @return Files 今ある物だけ
     */
    private function identify(array $paths, StaticPackage $package, bool $overwriteUnknown): array
    {
        $next = array_column($package->files, 'sha256', 'path');
        [$files, $unknown] = [[], []];

        foreach ($paths as $path) {
            $bytes = $this->remote->read($this->at($path));

            if ($bytes === null) {
                continue;
            }

            $sha256 = hash('sha256', $bytes);
            $files[$path] = [$sha256];
            if (pathinfo($path, PATHINFO_FILENAME) !== substr($sha256, 0, 32) && $sha256 !== ($next[$path] ?? null)) {
                $unknown[] = $path;
            }
        }

        if ($unknown !== [] && ! $overwriteUnknown) {
            throw new PublishFailed('公開先の一覧が前の形で中身の記録が無く、次のファイルを人が後から直したかどうか分かりません。何も変えていません。上書き・削除してよいと確かめてから、1 回だけ --overwrite を付けてください: '.implode(', ', $unknown));
        }

        return $files;
    }

    /**
     * これから置く物のうち、自分の物になる物。他人の物とぶつかれば、何も送らずに止まる。
     *
     * 中身がたまたま同じ、元からあるファイルは入れない（`$overwriteUnknown` でも）。入れると、後で自分の物として消してしまう。
     *
     * @param  Files  $recorded
     * @return Files 最後の 1 つが、これから置く中身
     */
    private function claim(StaticPackage $package, array $recorded, bool $overwriteUnknown): array
    {
        $mine = [];

        foreach ($package->files as ['path' => $path, 'sha256' => $sha256]) {
            $bytes = $this->remote->read($this->at($path));
            $existing = $bytes === null ? null : hash('sha256', $bytes);
            $known = $recorded[$path] ?? null;

            if ($existing !== null && ! in_array($existing, $known ?? [], true)) {
                if ($existing === $sha256) {
                    continue;
                }
                if (! $overwriteUnknown) {
                    throw new PublishFailed($known === null
                        ? "公開先に、この仕組みで置いていないファイルがあります: {$path}（上書きしてよければ --overwrite）"
                        : "公開先のファイルの中身が、この仕組みで置いた物と違います（後から人が置いたか、直した可能性があります）: {$path}（上書きしてよければ --overwrite）");
                }
            }

            $mine[$path] = [...array_values(array_diff($known ?? [], [$sha256])), $sha256];
        }

        return $mine;
    }

    /**
     * 消すのも HTML が先。画像を先に消すと、まだ在る古いページの画像が欠ける。
     *
     * @param  Files  $files
     * @return array{deleted: int, left: list<string>}
     */
    private function remove(array $files): array
    {
        $order = ['page' => 0, 'config' => 1, 'asset' => 2];
        $paths = array_keys($files);
        usort($paths, static fn (string $a, string $b): int => [$order[StaticPackage::kindOf($a)], $a] <=> [$order[StaticPackage::kindOf($b)], $b]);
        [$deleted, $left] = [0, []];

        foreach ($paths as $path) {
            $bytes = $this->remote->read($this->at($path));

            if ($bytes === null) {
                continue;
            }

            if (! in_array(hash('sha256', $bytes), $files[$path], true)) {
                $left[] = $path;

                continue;
            }

            $this->remote->delete($this->at($path));
            $deleted++;
        }

        return ['deleted' => $deleted, 'left' => $left];
    }

    /** 送りかけで切れた残り。この仕組みだけが使うフォルダの、この仕組みが付ける名前だけを消す */
    private function clearIncoming(): void
    {
        foreach ($this->remote->names(self::INCOMING) as $name) {
            if (preg_match('/\A[0-9a-f]{32}\z/', $name) === 1) {
                $this->remote->delete(self::INCOMING.'/'.$name);
            }
        }
    }

    private static function incoming(string $path): string
    {
        return self::INCOMING.'/'.substr(hash('sha256', $path), 0, 32);
    }

    /** @return array{files: Files, live: list<string>, oldPaths: list<string>} 置いた物の全部（前の形なら、パスだけ）と、最後に公開し終えた版の物 */
    private function inventory(bool $confirmPublicDir): array
    {
        $json = $this->remote->read(self::INVENTORY);

        if ($json === null) {
            return ['files' => [], 'live' => [], 'oldPaths' => []];
        }

        $data = json_decode($json, true);
        $old = is_array($data) && ($data['format'] ?? null) === self::OLD_FORMAT;

        if (! is_array($data) || (! $old && ($data['format'] ?? null) !== self::FORMAT) || ! is_array($data[$old ? 'paths' : 'files'] ?? null)) {
            throw new PublishFailed('公開先の一覧（inventory.json）を読めません');
        }

        if ($old && ! array_key_exists('publicDir', $data)) {
            if (! $confirmPublicDir) {
                throw new PublishFailed("公開先の一覧が前の形で、どの公開フォルダ（public_dir）の物か書かれていません。何も変えていません。前の公開も今の設定と同じ {$this->publicDir} だったと確かめてから、--confirm-public-dir を付けてください。違うか分からなければ、別の root を指定してください");
            }
        } elseif (($data['publicDir'] ?? null) !== $this->publicDir) {
            throw new PublishFailed('公開フォルダ（public_dir）が、前に公開したときと違います。何も変えていません。前と同じ public_dir に戻すか、別の root を指定してください');
        }

        $live = self::safePaths($data['live'] ?? []);

        if ($old) {
            return ['files' => [], 'live' => $live, 'oldPaths' => self::safePaths($data['paths'])];
        }

        $files = [];
        foreach (array_combine(self::safePaths(array_keys($data['files'])), $data['files']) as $path => $hashes) {
            if (! is_array($hashes) || $hashes === [] || array_filter($hashes, static fn (mixed $h): bool => ! is_string($h) || preg_match('/\A[0-9a-f]{64}\z/', $h) !== 1) !== []) {
                throw new PublishFailed('公開先の一覧（inventory.json）を読めません');
            }
            $files[$path] = array_values($hashes);
        }

        return ['files' => $files, 'live' => $live, 'oldPaths' => []];
    }

    /**
     * 公開先から読んだ物で削除先を決めるので、形を確かめてから使う。
     *
     * @return list<string>
     */
    private static function safePaths(mixed $paths): array
    {
        return array_map(
            static fn (mixed $path): string => is_string($path) && StaticPath::isSafe($path)
                ? $path
                : throw new PublishFailed('公開先の一覧に使えないパスがあります'),
            is_array($paths) ? array_values($paths) : [],
        );
    }

    /**
     * @param  Files  $files
     * @param  list<string>  $live
     */
    private function saveInventory(array $files, array $live): void
    {
        ksort($files, SORT_STRING);
        sort($live, SORT_STRING);
        VerifiedUpload::put($this->remote, self::INVENTORY, json_encode(
            ['format' => self::FORMAT, 'publicDir' => $this->publicDir, 'files' => (object) $files, 'live' => $live],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));
    }

    private function at(string $path): string
    {
        return $this->publicDir.'/'.$path;
    }
}
