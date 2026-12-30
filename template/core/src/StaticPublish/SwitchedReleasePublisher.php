<?php

declare(strict_types=1);

namespace AgentCms\Core\StaticPublish;

use AgentCms\Core\StaticExport\StaticPackage;
use AgentCms\Core\StaticExport\StaticPath;

/**
 * (ア) 版ごとのフォルダへ全部送って照合し、参照先を 1 回で付け替える。
 *
 *     <root>/_assets/<中身の hash>.png             ← 今の版と 1 つ前の版の画像・CSS
 *     <root>/releases/<版>/price/index.html
 *     <root>/releases/<版>/_assets → ../../_assets
 *     <root>/current → releases/<版>               ← 公開フォルダはここを指しておく
 *     <root>/.sitegrowkit-static/releases/<版>.json ← その版で置いた物の記録
 *
 * 公開側が見る版は、付け替えの前は全部が前の版、後は全部が新しい版になる。
 * 画像・CSS を版で分けないのは、付け替えの直前に HTML を受け取った訪問者が、
 * 後から前の版の画像を取りに来るため。名前が中身の hash なので、混ぜて置いても取り違えない。
 *
 * **消す・上書きするのは、記録にある物だけ。** 名前の形が同じでも、記録に無ければ他人の物として扱う。
 *
 * `Record` の `files` が null なのは、版のフォルダの中身を書いていなかった頃の記録。
 *
 * @phpstan-type Record array{files: list<string>|null, assets: list<string>}
 */
final class SwitchedReleasePublisher
{
    public const CURRENT = 'current';

    private const NEXT = 'current.next';

    private const RELEASES = 'releases';

    private const LISTS = '.sitegrowkit-static/releases';

    private const LIST_FORMAT = 'sitegrowkit.static-release/1';

    public function __construct(private readonly RemoteFiles $remote) {}

    public function publish(StaticPackage $package): PublishResult
    {
        $target = self::RELEASES.'/'.$package->version;
        $records = $this->records();
        $previous = $this->ownLink(self::CURRENT, $records);
        $this->ownLink(self::NEXT, $records);
        $record = $this->claim($package, $records);

        // 送る前に書く。途中で切れても、置きかけた物が自分の物だと分かる
        VerifiedUpload::put($this->remote, self::listOf($package->version), json_encode(
            ['format' => self::LIST_FORMAT, ...$record], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));
        $records = [...$records, 'v'.$package->version => $record];
        $sent = 0;

        // put() は、在る物も送った物も中身を照合してから戻る。全部戻った = 照合が済んだ
        foreach ($package->files as ['path' => $path]) {
            $at = self::isShared($path) ? $path : $target.'/'.$path;
            $sent += VerifiedUpload::put($this->remote, $at, $package->bytes($path)) ? 1 : 0;
        }

        $shared = array_filter(array_column($package->files, 'path'), self::isShared(...));
        if ($shared !== [] && $this->remote->readLink($target.'/'.StaticPackage::ASSETS) === null) {
            $this->remote->link('../../'.StaticPackage::ASSETS, $target.'/'.StaticPackage::ASSETS);
        }

        $unchanged = count($package->files) - $sent;

        if ($previous === $target) {
            return new PublishResult($package->version, $sent, $unchanged, 0);
        }

        $this->remote->delete(self::NEXT); // 前回、付け替えの直前で切れた残り
        $this->remote->link($target, self::NEXT);
        $this->remote->replace(self::NEXT, self::CURRENT);

        if ($this->remote->readLink(self::CURRENT) !== $target) {
            throw new PublishFailed('切り替えた後の参照先が新しい版ではありません');
        }

        try {
            ['deleted' => $deleted, 'left' => $left] = $this->prune($records, [$target, $previous]);

            return new PublishResult($package->version, $sent, $unchanged, $deleted, $left === [] ? null
                : '前の形の記録しか無く、中身を確かめられない古い版を残しました。要らなければ、フォルダごと手で消してください: '.implode(', ', $left));
        } catch (PublishFailed $e) {
            // 公開は済んでいる。失敗と報告すると、出ていないと誤解される
            return new PublishResult($package->version, $sent, $unchanged, 0, '公開は済みましたが、古い版の片付けが途中です: '.$e->getMessage());
        }
    }

    private static function isShared(string $path): bool
    {
        return str_starts_with($path, StaticPackage::ASSETS.'/');
    }

    private static function listOf(string $version): string
    {
        return self::LISTS."/{$version}.json";
    }

    /**
     * 自分が置いた物の記録。読めない記録は null（版が自分の物であることだけは分かる）。
     *
     * 数字だけの版を PHP が整数の key に変えるので、頭に `v` を付ける。
     *
     * @return array<string, Record|null>
     */
    private function records(): array
    {
        $records = [];

        foreach ($this->remote->names(self::LISTS) as $name) {
            if (preg_match('/\A([0-9a-f]{16})\.json\z/', $name, $m) !== 1) {
                continue;
            }

            $data = json_decode($this->remote->read(self::LISTS.'/'.$name) ?? '', true);
            $known = is_array($data) && ($data['format'] ?? null) === self::LIST_FORMAT;
            $old = $known && ! array_key_exists('files', $data);
            $files = $known && ! $old ? self::safePaths($data['files']) : null;
            $assets = $known ? self::safePaths($data['assets'] ?? null) : null;
            $records['v'.$m[1]] = ($files === null && ! $old) || $assets === null ? null : ['files' => $files, 'assets' => $assets];
        }

        return $records;
    }

    /**
     * 公開先から読んだ物で削除先を決めるので、形を確かめてから使う。
     *
     * @return list<string>|null
     */
    private static function safePaths(mixed $list): ?array
    {
        $paths = is_array($list) ? array_values(array_filter($list, static fn (mixed $p): bool => is_string($p) && StaticPath::isSafe($p))) : null;

        return $paths !== null && count($paths) === count($list) ? $paths : null;
    }

    /**
     * 参照先を読む。自分が置いた版を指していなければ、ほかの仕組みの物なので付け替えない。
     *
     * @param  array<string, Record|null>  $records
     */
    private function ownLink(string $link, array $records): ?string
    {
        $to = $this->remote->readLink($link);

        if ($to !== null && (dirname($to) !== self::RELEASES || ! array_key_exists('v'.basename($to), $records))) {
            throw new PublishFailed("{$link} が、この仕組みで置いていない場所を指しています。何も変えていません。別の root を指定してください");
        }

        return $to;
    }

    /**
     * これから置く物のうち、自分の物になる物。他人の物とぶつかれば、何も送らずに止まる。
     *
     * @param  array<string, Record|null>  $records
     * @return Record
     */
    private function claim(StaticPackage $package, array $records): array
    {
        $release = self::RELEASES.'/'.$package->version;

        if (! array_key_exists('v'.$package->version, $records) && $this->remote->names($release) !== []) {
            throw new PublishFailed("公開先に、この仕組みで置いていないフォルダがあります: {$release}");
        }

        $placed = array_merge(...array_column(array_filter($records), 'assets'));
        $record = ['files' => [], 'assets' => []];

        foreach ($package->files as ['path' => $path, 'sha256' => $sha256]) {
            if (! self::isShared($path)) {
                $record['files'][] = $path;

                continue;
            }

            $existing = in_array($path, $placed, true) ? null : $this->remote->read($path);

            if ($existing === null) {
                $record['assets'][] = $path;
            } elseif (hash('sha256', $existing) !== $sha256) {
                throw new PublishFailed("公開先に、この仕組みで置いていないファイルがあります: {$path}");
            } // 中身が同じ物は使わせてもらい、記録には載せない（載せると後で消してしまう）
        }

        return $record;
    }

    /**
     * 今の版と 1 つ前だけを残す。消すのは記録にある物だけで、記録そのものは最後に消す。
     *
     * 前の形の記録しか無い版は、フォルダが在る間は記録ごと残して知らせる。人がフォルダを消せば、次の公開で片付く。
     *
     * @param  array<string, Record|null>  $records
     * @param  list<string|null>  $keep
     * @return array{deleted: int, left: list<string>}
     */
    private function prune(array $records, array $keep): array
    {
        if (in_array(null, $records, true)) {
            throw new PublishFailed('公開先の記録（.sitegrowkit-static/releases）に読めない物があるので、何も消していません');
        }

        [$kept, $left] = [[], []];
        foreach ($records as $v => $record) {
            $release = self::RELEASES.'/'.substr($v, 1);
            if (in_array($release, $keep, true)) {
                $kept[$v] = $record;
            } elseif ($record['files'] === null && $this->remote->names($release) !== []) {
                $kept[$v] = $record;
                $left[] = $release;
            }
        }

        $used = array_merge(...array_column($kept, 'assets'));
        $old = array_diff_key($records, $kept);

        foreach ($old as $v => ['files' => $files, 'assets' => $assets]) {
            $this->removeRelease(self::RELEASES.'/'.substr($v, 1), $files ?? []);
            foreach (array_diff($assets, $used) as $path) {
                $this->deleteWithPartial($path);
            }
            $this->deleteWithPartial(self::listOf(substr($v, 1)));
        }

        return ['deleted' => count($old), 'left' => $left];
    }

    /** @param list<string> $files */
    private function removeRelease(string $release, array $files): void
    {
        $this->remote->delete($release.'/'.StaticPackage::ASSETS);
        $dirs = [$release => true];

        foreach ($files as $path) {
            $this->deleteWithPartial($release.'/'.$path);
            for ($dir = dirname($path); $dir !== '.'; $dir = dirname($dir)) {
                $dirs[$release.'/'.$dir] = true;
            }
        }

        krsort($dirs, SORT_STRING); // 中のフォルダが先
        foreach (array_keys($dirs) as $dir) {
            $this->remote->removeEmptyDir($dir);
        }
    }

    /** 送りかけで切れた仮の名前の物も、いっしょに消す */
    private function deleteWithPartial(string $path): void
    {
        $this->remote->delete($path);
        $this->remote->delete($path.VerifiedUpload::PARTIAL_SUFFIX);
    }
}
