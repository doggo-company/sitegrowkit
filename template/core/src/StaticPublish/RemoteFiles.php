<?php

declare(strict_types=1);

namespace AgentCms\Core\StaticPublish;

/**
 * 公開先のファイル操作。パスは接続先の置き場所からの相対。
 *
 * **「無い」と「確かめられなかった」を混ぜない。** 切れた接続を「ファイルが無い」と読むと、
 * 消してはいけない物を消す。確かめられなければ `PublishFailed` を投げる。
 */
interface RemoteFiles
{
    /** 無ければ null */
    public function read(string $path): ?string;

    /** 親フォルダも作る。途中で切れると**書きかけが残る**ので、公開中の名前へ直接書かない */
    public function write(string $path, string $bytes): void;

    /** `$to` があっても、見えない瞬間を作らずに置き換える。`$to` の親フォルダが無ければ作る */
    public function replace(string $from, string $to): void;

    /** 無ければ何もしない */
    public function delete(string $path): void;

    /** 参照先（symlink）を作る。`$target` は `$link` の場所から見た相対パス */
    public function link(string $target, string $link): void;

    /** 参照先。無ければ null。参照先ではない実物があれば投げる */
    public function readLink(string $link): ?string;

    /**
     * フォルダの中の名前。無ければ空
     *
     * @return list<string>
     */
    public function names(string $dir): array;

    /** 空のフォルダだけを消す。何か残っていれば（人が置いた物かもしれないので）何もしない */
    public function removeEmptyDir(string $dir): void;
}
