<?php

declare(strict_types=1);

namespace AgentCms\Core\StaticPublish;

/**
 * 1 ファイルを、**途中の姿を見せずに**置く。
 *
 * 仮の名前へ書く → 読み戻して照合する → 名前を置き換える。
 * だから本来の名前で在るファイルは、いつ切れても必ず完全である。
 */
final class VerifiedUpload
{
    public const PARTIAL_SUFFIX = '.sgk-part';

    /**
     * @param  string|null  $partial  仮の名前。省くと本来の名前の隣。公開フォルダへ直接置くときは、公開フォルダの外を渡す
     * @return bool 送ったら true。同じ中身が既に在れば false
     */
    public static function put(RemoteFiles $remote, string $path, string $bytes, ?string $partial = null): bool
    {
        $current = $remote->read($path);

        if ($current !== null && hash_equals(hash('sha256', $bytes), hash('sha256', $current))) {
            return false;
        }

        $partial ??= $path.self::PARTIAL_SUFFIX;

        try {
            $remote->write($partial, $bytes);

            if (hash('sha256', $remote->read($partial) ?? '') !== hash('sha256', $bytes)) {
                throw new RemoteRefused("送った中身が一致しません: {$path}");
            }

            $remote->replace($partial, $path);
        } catch (RemoteRefused $e) {
            // まだつながっている。いま送りかけた 1 つだけを消す（切れた・黙ったときは、次の公開が終わるまで残る）
            try {
                $remote->delete($partial);
            } catch (PublishFailed) {
                // 片付けの失敗で、止まった理由を隠さない
            }

            throw $e;
        }

        return true;
    }
}
