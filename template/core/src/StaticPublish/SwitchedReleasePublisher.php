<?php

declare(strict_types=1);

namespace AgentCms\Core\StaticPublish;

use AgentCms\Core\StaticExport\StaticPackage;

/**
 * (ア) 版ごとのフォルダへ全部送って照合し、参照先を 1 回で付け替える。
 *
 *     <root>/assets/<中身の hash>.png              ← 今の版と 1 つ前の版の画像・CSS
 *     <root>/releases/<版>/price/index.html
 *     <root>/releases/<版>/assets → ../../assets
 *     <root>/current → releases/<版>               ← 公開フォルダはここを指しておく
 *
 * 公開側が見る版は、付け替えの前は全部が前の版、後は全部が新しい版になる。
 * 画像・CSS を版で分けないのは、付け替えの直前に HTML を受け取った訪問者が、
 * 後から前の版の画像を取りに来るため。名前が中身の hash なので、混ぜて置いても取り違えない。
 */
final class SwitchedReleasePublisher
{
    public const CURRENT = 'current';

    private const NEXT = 'current.next';

    private const RELEASES = 'releases';

    private const ASSETS = 'assets';

    /** 版ごとの画像・CSS の一覧。片付けてよい物を決めるのに使う */
    private const LISTS = '.sitegrowkit-static/releases';

    private const LIST_FORMAT = 'sitegrowkit.static-release/1';

    public function __construct(private readonly RemoteFiles $remote) {}

    public function publish(StaticPackage $package): PublishResult
    {
        $target = self::RELEASES.'/'.$package->version;
        $previous = $this->remote->readLink(self::CURRENT);
        $shared = array_values(array_filter(array_column($package->files, 'path'), self::isShared(...)));
        VerifiedUpload::put($this->remote, self::LISTS."/{$package->version}.json", json_encode(
            ['format' => self::LIST_FORMAT, 'assets' => $shared], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));
        $sent = 0;

        // put() は、在る物も送った物も中身を照合してから戻る。全部戻った = 照合が済んだ
        foreach ($package->files as ['path' => $path]) {
            $at = self::isShared($path) ? $path : $target.'/'.$path;
            $sent += VerifiedUpload::put($this->remote, $at, $package->bytes($path)) ? 1 : 0;
        }

        if ($shared !== [] && $this->remote->readLink($target.'/'.self::ASSETS) === null) {
            $this->remote->link('../../'.self::ASSETS, $target.'/'.self::ASSETS);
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
            return new PublishResult($package->version, $sent, $unchanged, $this->prune([$target, $previous]));
        } catch (PublishFailed $e) {
            // 公開は済んでいる。失敗と報告すると、出ていないと誤解される
            return new PublishResult($package->version, $sent, $unchanged, 0, '公開は済みましたが、古い版の片付けが途中です: '.$e->getMessage());
        }
    }

    private static function isShared(string $path): bool
    {
        return str_starts_with($path, self::ASSETS.'/');
    }

    /**
     * 今の版と 1 つ前だけを残す。**自分が作る形の名前だけ**を消す。
     *
     * @param  list<string|null>  $keep
     */
    private function prune(array $keep): int
    {
        $deleted = 0;

        foreach ($this->remote->names(self::RELEASES) as $name) {
            if (preg_match('/\A[0-9a-f]{16}\z/', $name) === 1 && ! in_array(self::RELEASES.'/'.$name, $keep, true)) {
                // 先に参照だけを外す。フォルダごと消すときに、共有の画像まで辿らせない
                $this->remote->delete(self::RELEASES.'/'.$name.'/'.self::ASSETS);
                $this->remote->deleteTree(self::RELEASES.'/'.$name);
                $deleted++;
            }
        }

        $this->pruneAssets(array_values(array_filter($keep)));

        return $deleted;
    }

    /** @param list<string> $keep */
    private function pruneAssets(array $keep): void
    {
        $used = [];
        $lists = [];

        foreach ($keep as $release) {
            $name = basename($release).'.json';
            $json = $this->remote->read(self::LISTS.'/'.$name);
            $data = $json === null ? null : json_decode($json, true);

            if (! is_array($data) || ($data['format'] ?? null) !== self::LIST_FORMAT || ! is_array($data['assets'] ?? null)) {
                return; // 使っている画像が分からないときは、何も消さない
            }
            array_push($used, ...array_values($data['assets']));
            $lists[] = $name;
        }

        foreach ($this->remote->names(self::ASSETS) as $name) {
            // 書きかけ（.sgk-part）も、この形なら自分の物
            if (preg_match('/\A[0-9a-f]{32}\.[a-z0-9]+(\.sgk-part)?\z/', $name) === 1 && ! in_array(self::ASSETS.'/'.$name, $used, true)) {
                $this->remote->delete(self::ASSETS.'/'.$name);
            }
        }

        foreach ($this->remote->names(self::LISTS) as $name) {
            if (preg_match('/\A[0-9a-f]{16}\.json(\.sgk-part)?\z/', $name) === 1 && ! in_array($name, $lists, true)) {
                $this->remote->delete(self::LISTS.'/'.$name);
            }
        }
    }
}
