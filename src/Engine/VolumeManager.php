<?php

declare(strict_types=1);

namespace DockerHandler\Engine;

use DockerHandler\Util\Paths;

final class VolumeManager
{
    public function __construct(
        public readonly StateManager $state,
        public readonly ComposeConfig $config,
    ) {
    }

    public function ensureVolumes(): void
    {
        foreach (array_keys($this->config->volumes) as $volumeName) {
            $path = $this->state->getVolumePath((string) $volumeName);
            Paths::ensureDirectory($path);
            EngineRuntime::debug("Volume '{$volumeName}' -> {$path}");
        }
    }

    public function resolveVolumePath(?string $hostPath, string $serviceName): ?string
    {
        if ($hostPath === null) {
            return null;
        }
        if (!str_starts_with($hostPath, '/') && !str_starts_with($hostPath, '.') && !str_starts_with($hostPath, '~')) {
            $normalized = str_replace('-', '_', $hostPath);
            if (array_key_exists($hostPath, $this->config->volumes) || array_key_exists($normalized, $this->config->volumes)) {
                $path = $this->state->getVolumePath($hostPath);
                Paths::ensureDirectory($path);
                return $path;
            }
        }
        if (str_starts_with($hostPath, '.')) {
            return $this->config->projectDir . '/' . $hostPath;
        }
        if (str_starts_with($hostPath, '~')) {
            return Paths::expandUser($hostPath);
        }
        return $hostPath;
    }

    /**
     * @return list<string>
     */
    public function getRunArgs(string $serviceName): array
    {
        $service = $this->config->services[$serviceName];
        $args = [];
        foreach ($service['volumes'] as $volume) {
            $container = $volume['container'];
            if ($volume['host'] === null) {
                $host = $this->state->getAnonymousVolumePath($serviceName, (string) $container);
            } else {
                $host = $this->resolveVolumePath((string) $volume['host'], $serviceName);
            }
            if ($host === null || $host === '') {
                continue;
            }
            if (($volume['mode'] ?? 'rw') === 'ro') {
                EngineRuntime::warn(
                    "Service '{$serviceName}' volume {$container}: read-only mounts are not supported by udocker; mounting it read-write"
                );
            }
            if (!file_exists($host)) {
                Paths::ensureDirectory($host);
                EngineRuntime::debug("Created mount directory: {$host}");
            }
            $args[] = '-v';
            $args[] = "{$host}:{$container}";
        }
        return $args;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function tmpfsEntries(string $serviceName): array
    {
        $entries = [];
        foreach ($this->config->services[$serviceName]['tmpfs'] ?? [] as $raw) {
            $spec = trim((string) $raw);
            if ($spec === '') {
                continue;
            }
            $position = strpos($spec, ':');
            $target = trim($position === false ? $spec : substr($spec, 0, $position));
            $options = $position === false ? '' : trim(substr($spec, $position + 1));
            if (!str_starts_with($target, '/') || $target === '/') {
                EngineRuntime::warn("Service '{$serviceName}' tmpfs target '{$target}' is invalid; skipping");
                continue;
            }
            $entries[] = [$target, $options];
        }
        return $entries;
    }

    private function ensureTmpfsDir(string $path): void
    {
        Paths::ensureDirectory($path);
        @chmod($path, 01777);
    }

    private function isBindSource(?string $source): bool
    {
        return is_string($source)
            && (str_starts_with($source, '/') || str_starts_with($source, '.') || str_starts_with($source, '~'));
    }

    public function populateVolumes(string $serviceName, string $rootfs): void
    {
        $root = rtrim($rootfs, '/');
        if (!is_dir($root)) {
            return;
        }

        foreach ($this->config->services[$serviceName]['volumes'] as $volume) {
            if ($this->isBindSource($volume['host'])) {
                continue;
            }
            $containerPath = $volume['container'];
            if (!is_string($containerPath) || $containerPath === '/') {
                continue;
            }
            if ($volume['host'] === null) {
                $host = $this->state->getAnonymousVolumePath($serviceName, $containerPath);
            } else {
                $host = $this->resolveVolumePath((string) $volume['host'], $serviceName);
            }
            if ($host === null || $host === '') {
                continue;
            }
            try {
                Paths::ensureDirectory($host);
                if (!Paths::isDirectoryEmpty($host)) {
                    continue;
                }
            } catch (\Throwable $error) {
                EngineRuntime::warn("Could not inspect volume {$host} for copy-up: {$error->getMessage()}");
                continue;
            }

            $source = $root . '/' . ltrim($containerPath, '/');
            if (!is_dir($source)) {
                continue;
            }
            EngineRuntime::info("Copying image content into volume {$host} from {$containerPath}");
            try {
                EngineRuntime::copyTree($source, $host);
            } catch (\Throwable $error) {
                EngineRuntime::warn("Could not copy image content into volume {$host}: {$error->getMessage()}");
            }
        }
    }

    /**
     * @return list<string>
     */
    public function getTmpfsArgs(string $serviceName): array
    {
        $args = [];
        foreach ($this->tmpfsEntries($serviceName) as [$target, $options]) {
            $host = $this->state->getTmpfsPath($serviceName, $target);
            $this->ensureTmpfsDir($host);
            if ($options !== '') {
                EngineRuntime::warn(
                    "Service '{$serviceName}' tmpfs {$target}: options '{$options}' are not enforced"
                );
            }
            $args[] = '-v';
            $args[] = "{$host}:{$target}";
        }
        return $args;
    }

    public function resetTmpfs(string $serviceName): void
    {
        foreach ($this->tmpfsEntries($serviceName) as [$target, $_]) {
            $path = $this->state->getTmpfsPath($serviceName, $target);
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } else {
                EngineRuntime::removeRecursive($path);
            }
            $this->ensureTmpfsDir($path);
        }
    }

    public function cleanupTmpfs(string $serviceName): void
    {
        $serviceDir = null;
        foreach ($this->tmpfsEntries($serviceName) as [$target, $_]) {
            $path = $this->state->getTmpfsPath($serviceName, $target);
            $serviceDir = dirname($path);
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } else {
                EngineRuntime::removeRecursive($path);
            }
        }
        if ($serviceDir !== null) {
            @rmdir($serviceDir);
            @rmdir(dirname($serviceDir));
        }
    }
}
