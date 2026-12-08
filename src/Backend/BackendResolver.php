<?php

declare(strict_types=1);

namespace DockerHandler\Backend;

use DockerHandler\Exception\BackendError;
use DockerHandler\Util\Executable;
use DockerHandler\Util\Shell;

final class BackendResolver
{
    public const COMPOSE_ENV = 'COMPOSE_OVERLAY_COMPOSE';

    /**
     * @param null|callable(string): bool $isExecutable
     * @param array<string, string>|null $env
     */
    public function __construct(
        private readonly ?DockerBackend $docker = null,
        private readonly ?UdockerBackend $udocker = null,
        private readonly mixed $isExecutable = null,
        private readonly ?array $env = null,
    ) {
    }

    public static function resolveBackend(?string $spec = null): ComposeBackend
    {
        return (new self())->resolve($spec);
    }

    public function resolve(?string $spec = null): ComposeBackend
    {
        $raw = $spec;
        if ($raw === null) {
            $raw = $this->getenv(self::COMPOSE_ENV);
        }
        $raw = trim((string) $raw);
        $lowered = strtolower($raw);

        if ($raw === '' || $lowered === 'auto') {
            return $this->autoBackend();
        }

        if (in_array($lowered, ['docker', 'docker-compose'], true)) {
            return $this->docker()->resolve($lowered);
        }

        if (in_array($lowered, ['udocker', 'udocker-compose'], true)) {
            return $this->udocker()->resolve();
        }

        try {
            $parts = Shell::split($raw);
        } catch (\InvalidArgumentException $error) {
            throw new BackendError("cannot parse compose command '{$raw}': {$error->getMessage()}", 0, $error);
        }
        if ($parts === []) {
            throw new BackendError('the compose command is empty');
        }
        if (!$this->isExecutable($parts[0])) {
            throw new BackendError("compose command not found: '{$parts[0]}'");
        }
        return new ComposeBackend($parts, 'custom');
    }

    private function autoBackend(): ComposeBackend
    {
        $found = $this->docker()->find();
        if ($found !== null) {
            return $found;
        }

        $found = $this->udocker()->find();
        if ($found !== null) {
            return $found;
        }

        throw new BackendError(
            'no compose command found: install the docker compose plugin (`docker compose version`) or the standalone `docker-compose`, or install `udocker` for the embedded udocker-compose backend; you can also pass --compose-command'
        );
    }

    private function docker(): DockerBackend
    {
        return $this->docker ?? new DockerBackend();
    }

    private function udocker(): UdockerBackend
    {
        return $this->udocker ?? new UdockerBackend();
    }

    private function isExecutable(string $program): bool
    {
        if (is_callable($this->isExecutable)) {
            return (bool) ($this->isExecutable)($program);
        }
        return Executable::isExecutable($program);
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
