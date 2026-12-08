<?php

declare(strict_types=1);

namespace DockerHandler\Util;

final class ProcessResult
{
    public function __construct(
        public readonly int $exitCode,
        public readonly string $stdout = '',
        public readonly string $stderr = '',
        public readonly bool $signaled = false,
        public readonly ?int $termSignal = null,
    ) {
    }

    public function succeeded(): bool
    {
        return $this->exitCode === 0;
    }
}
