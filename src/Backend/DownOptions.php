<?php

declare(strict_types=1);

namespace DockerHandler\Backend;

final class DownOptions
{
    /**
     * @param list<string> $extra
     */
    public function __construct(
        public readonly bool $volumes = false,
        public readonly bool $removeOrphans = false,
        public readonly ?string $rmi = null,
        public readonly ?int $timeout = null,
        public readonly array $extra = [],
    ) {
    }
}
