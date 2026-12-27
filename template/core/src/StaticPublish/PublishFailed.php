<?php

declare(strict_types=1);

namespace AgentCms\Core\StaticPublish;

/** 送信を止めた理由。**接続先の鍵・合言葉を文言に入れない** */
final class PublishFailed extends \RuntimeException {}
