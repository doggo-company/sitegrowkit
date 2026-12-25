<?php

declare(strict_types=1);

namespace AgentCms\Core\StaticPublish;

use AgentCms\Core\StaticExport\StaticPackage;

/**
 * (ア) 版ごとのフォルダへ全部送って照合し、参照先を 1 回で付け替える。
 *
 *     <root>/releases/<版>/…
 *     <root>/current → releases/<版>   ← 公開フォルダはここを指しておく
 *
 * 公開側が見る版は、付け替えの前は全部が前の版、後は全部が新しい版になる。
 */
final class SwitchedReleasePublisher
{
    public const CURRENT = 'current';

    private const NEXT = 'current.next';

    private const RELEASES = 'releases';

    public function __construct(private readonly RemoteFiles $remote) {}

    public function publish(StaticPackage $package): PublishResult
    {
        $target = self::RELEASES.'/'.$package->version;
        $previous = $this->remote->readLink(self::CURRENT);
        $sent = 0;

        // put() は、在る物も送った物も中身を照合してから戻る。全部戻った = 照合が済んだ
        foreach ($package->files as ['path' => $path]) {
            $sent += VerifiedUpload::put($this->remote, $target.'/'.$path, $package->bytes($path)) ? 1 : 0;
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
                $this->remote->deleteTree(self::RELEASES.'/'.$name);
                $deleted++;
            }
        }

        return $deleted;
    }
}
