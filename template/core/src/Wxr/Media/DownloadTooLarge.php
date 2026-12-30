<?php

declare(strict_types=1);

namespace AgentCms\Core\Wxr\Media;

use RuntimeException;

/**
 * 上限を超えたので、**こちらから**転送を止めた印。
 *
 * 進捗 callback から投げると、HTTP クライアントが例外の連なりの中へ入れて返す。
 * 書きかけの大きさや curl の番号から推し量らずに、「大きすぎた」と言い切るために使う。
 */
final class DownloadTooLarge extends RuntimeException {}
