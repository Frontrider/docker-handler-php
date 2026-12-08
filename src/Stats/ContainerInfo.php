<?php

declare(strict_types=1);

namespace DockerHandler\Stats;

final class ContainerInfo
{
    public function __construct(
        public readonly string $service,
        public readonly ?string $container = null,
        public readonly ?string $id = null,
        public readonly ?string $state = null,
    ) {
    }

    /**
     * @return array{service: string, container: ?string, id: ?string, state: ?string}
     */
    public function toArray(): array
    {
        return [
            'service' => $this->service,
            'container' => $this->container,
            'id' => $this->id,
            'state' => $this->state,
        ];
    }
}
