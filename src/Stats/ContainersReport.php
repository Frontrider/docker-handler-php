<?php

declare(strict_types=1);

namespace DockerHandler\Stats;

final class ContainersReport
{
    /**
     * @param list<ContainerInfo> $containers
     */
    public function __construct(
        public readonly string $project,
        public readonly array $containers = [],
    ) {
    }

    /**
     * @return array{project: string, containers: list<array<string, ?string>>}
     */
    public function toArray(): array
    {
        return [
            'project' => $this->project,
            'containers' => array_map(
                static fn (ContainerInfo $item): array => $item->toArray(),
                $this->containers
            ),
        ];
    }
}
