<?php

declare(strict_types=1);

namespace DockerHandler\Runtime;

final class ServiceStatus
{
    public function __construct(
        public readonly string $name,
        public readonly ?string $container = null,
        public readonly string $status = 'unknown',
        public readonly ?int $pid = null,
    ) {
    }

    public function isRunning(): bool
    {
        return strtolower($this->status) === 'running';
    }
}
