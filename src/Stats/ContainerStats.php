<?php

declare(strict_types=1);

namespace DockerHandler\Stats;

final class ContainerStats
{
    public function __construct(
        public readonly string $container,
        public readonly ?string $cpu = null,
        public readonly ?string $memory = null,
        public readonly ?string $memoryPercent = null,
    ) {
    }

    /**
     * @return array{container: string, cpu: ?string, memory: ?string, memory_percent: ?string}
     */
    public function toArray(): array
    {
        return [
            'container' => $this->container,
            'cpu' => $this->cpu,
            'memory' => $this->memory,
            'memory_percent' => $this->memoryPercent,
        ];
    }
}
