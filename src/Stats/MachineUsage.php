<?php

declare(strict_types=1);

namespace DockerHandler\Stats;

final class MachineUsage
{
    public function __construct(
        public readonly ?float $cpuPercent = null,
        public readonly ?int $memoryUsedBytes = null,
        public readonly ?int $memoryTotalBytes = null,
        public readonly ?float $memoryUsedPercent = null,
    ) {
    }

    /**
     * @return array{cpu_percent: ?float, memory_used_bytes: ?int, memory_total_bytes: ?int, memory_used_percent: ?float}
     */
    public function toArray(): array
    {
        return [
            'cpu_percent' => $this->cpuPercent,
            'memory_used_bytes' => $this->memoryUsedBytes,
            'memory_total_bytes' => $this->memoryTotalBytes,
            'memory_used_percent' => $this->memoryUsedPercent,
        ];
    }
}
