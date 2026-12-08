<?php

declare(strict_types=1);

namespace DockerHandler\Backend;

use DockerHandler\Exception\BackendError;
use DockerHandler\Util\Executable;
use DockerHandler\Util\Process;

final class DockerBackend
{
    private const PROBE_TIMEOUT = 15.0;

    /**
     * @param null|callable(string): ?string $which
     * @param null|callable(string): bool $probe
     */
    public function __construct(
        private readonly mixed $which = null,
        private readonly mixed $probe = null,
    ) {
    }

    public function find(): ?ComposeBackend
    {
        $docker = $this->which('docker');
        if ($docker !== null && $this->composePluginAvailable($docker)) {
            return new ComposeBackend([$docker, 'compose'], 'docker');
        }

        $standalone = $this->which('docker-compose');
        if ($standalone !== null) {
            return new ComposeBackend([$standalone], 'docker-compose');
        }
        return null;
    }

    public function resolve(string $spec): ComposeBackend
    {
        return $spec === 'docker' ? $this->pluginBackend() : $this->standaloneBackend();
    }

    public function pluginBackend(): ComposeBackend
    {
        $docker = $this->which('docker');
        if ($docker === null) {
            throw new BackendError('`docker` was not found on PATH');
        }
        if (!$this->composePluginAvailable($docker)) {
            throw new BackendError(
                '`docker compose` is not available; install the compose plugin, or use --compose-command \'docker-compose\''
            );
        }
        return new ComposeBackend([$docker, 'compose'], 'docker');
    }

    public function standaloneBackend(): ComposeBackend
    {
        $standalone = $this->which('docker-compose');
        if ($standalone === null) {
            throw new BackendError('`docker-compose` was not found on PATH');
        }
        return new ComposeBackend([$standalone], 'docker-compose');
    }

    public function composePluginAvailable(string $docker): bool
    {
        if (is_callable($this->probe)) {
            return (bool) ($this->probe)($docker);
        }
        try {
            $result = Process::run(
                [$docker, 'compose', 'version'],
                null,
                null,
                true,
                self::PROBE_TIMEOUT
            );
        } catch (\Throwable) {
            return false;
        }
        return $result->exitCode === 0;
    }

    private function which(string $program): ?string
    {
        if (is_callable($this->which)) {
            return ($this->which)($program);
        }
        return Executable::which($program);
    }
}
