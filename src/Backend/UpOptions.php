<?php

declare(strict_types=1);

namespace DockerHandler\Backend;

final class UpOptions
{
    /**
     * @param list<string> $services
     * @param list<string> $extra
     */
    public function __construct(
        public readonly bool $build = false,
        public readonly bool $forceRecreate = false,
        public readonly bool $removeOrphans = false,
        public readonly bool $wait = false,
        public readonly ?int $waitTimeout = null,
        public readonly bool $attach = false,
        public readonly array $services = [],
        public readonly array $extra = [],
    ) {
    }
}
