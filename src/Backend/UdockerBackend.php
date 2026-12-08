<?php

declare(strict_types=1);

namespace DockerHandler\Backend;

use DockerHandler\Exception\BackendError;
use DockerHandler\Util\Executable;
use DockerHandler\Util\Paths;

/**
 * Marker backend for udocker.
 *
 * There is no udocker-compose CLI in this port. ComposeRunner executes the PHP
 * engine in-process when it sees this backend kind.
 */
final class UdockerBackend
{
    public const UDOCKER_ENV = 'UDOCKER_COMPOSE_UDOCKER';

    /**
     * @param null|callable(string): ?string $which
     * @param array<string, string>|null $env
     */
    public function __construct(
        private readonly mixed $which = null,
        private readonly ?array $env = null,
    ) {
    }

    public function find(): ?ComposeBackend
    {
        return $this->udockerAvailable() ? $this->backend() : null;
    }

    public function resolve(): ComposeBackend
    {
        if (!$this->udockerAvailable()) {
            throw new BackendError(
                '`udocker` was not found; install udocker or point UDOCKER_COMPOSE_UDOCKER at it'
            );
        }
        return $this->backend();
    }

    public function udockerAvailable(): bool
    {
        $configured = $this->getenv(self::UDOCKER_ENV);
        if (is_string($configured) && $configured !== '') {
            return Executable::isExecutable(Paths::expandUser($configured));
        }
        return $this->which('udocker') !== null;
    }

    private function backend(): ComposeBackend
    {
        return new ComposeBackend([], 'udocker-compose');
    }

    private function which(string $program): ?string
    {
        if (is_callable($this->which)) {
            return ($this->which)($program);
        }
        return Executable::which($program);
    }

    private function getenv(string $name): ?string
    {
        if ($this->env !== null) {
            return $this->env[$name] ?? null;
        }
        $value = getenv($name);
        return is_string($value) ? $value : null;
    }
}
