<?php

declare(strict_types=1);

namespace AgentCms\Core\StaticPublish;

final readonly class PublishResult
{
    public function __construct(
        public string $version,
        public int $sent,
        public int $unchanged,
        public int $deleted,
        public ?string $warning = null,
    ) {}
}
