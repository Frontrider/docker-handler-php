<?php

declare(strict_types=1);

namespace DockerHandler\Engine;

use DockerHandler\Util\Json;
use DockerHandler\Util\Paths;

/**
 * Manage runtime state in the project's .udocker-compose directory.
 *
 * This is the state-file and path layout half of the Python engine. Process
 * supervision itself is outside the scope of the library port.
 */
final class StateManager
{
    public const STATE_DIR_NAME = '.udocker-compose';

    public readonly string $base;
    public readonly string $pidsDir;
    public readonly string $logsDir;
    public readonly string $volumesDir;
    public readonly string $networkDir;
    public readonly string $stateFile;
    public readonly string $composePidFile;

    public function __construct(string $projectDir, public readonly string $projectName)
    {
        $this->base = rtrim($projectDir, '/') . '/' . self::STATE_DIR_NAME;
        $this->pidsDir = $this->base . '/pids';
        $this->logsDir = $this->base . '/logs';
        $this->volumesDir = $this->base . '/volumes';
        $this->networkDir = $this->base . '/network';
        $this->stateFile = $this->base . '/state.json';
        $this->composePidFile = $this->base . '/compose.pid';
    }

    public function init(): void
    {
        foreach ([$this->pidsDir, $this->logsDir, $this->volumesDir, $this->networkDir] as $directory) {
            Paths::ensureDirectory($directory);
        }
        if (!file_exists($this->stateFile)) {
            $this->saveState([]);
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function loadState(): array
    {
        if (!file_exists($this->stateFile)) {
            return [];
        }
        $text = @file_get_contents($this->stateFile);
        if ($text === false) {
            return [];
        }
        try {
            $state = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        return is_array($state) ? $state : [];
    }

    /**
     * @param array<string, array<string, mixed>> $state
     */
    public function saveState(array $state): void
    {
        Paths::ensureDirectory(dirname($this->stateFile));
        file_put_contents($this->stateFile, Json::encode($state));
    }

    /**
     * @param array<string, mixed> $values
     */
    public function setServiceState(string $name, array $values): void
    {
        $state = $this->loadState();
        $state[$name] = array_merge($state[$name] ?? [], $values);
        $this->saveState($state);
    }

    /**
     * @return array<string, mixed>
     */
    public function getServiceState(string $name): array
    {
        return $this->loadState()[$name] ?? [];
    }

    public function removeServiceState(string $name): void
    {
        $state = $this->loadState();
        unset($state[$name]);
        $this->saveState($state);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getAllStates(): array
    {
        return $this->loadState();
    }

    public function savePid(string $serviceName, int $pid): void
    {
        Paths::ensureDirectory($this->pidsDir);
        file_put_contents($this->pidFile($serviceName), (string) $pid);
    }

    public function getPid(string $serviceName): ?int
    {
        $file = $this->pidFile($serviceName);
        if (!file_exists($file)) {
            return null;
        }
        $text = trim((string) @file_get_contents($file));
        if ($text === '' || preg_match('/^-?\d+$/', $text) !== 1) {
            @unlink($file);
            return null;
        }
        $pid = (int) $text;

        // Reap our own child first. A zombie still answers posix_kill(pid, 0),
        // so waitpid is what tells us the service actually exited.
        if (function_exists('pcntl_waitpid')) {
            $status = 0;
            $waited = @pcntl_waitpid($pid, $status, WNOHANG);
            if ($waited === $pid) {
                $code = 1;
                if (function_exists('pcntl_wifexited') && pcntl_wifexited($status)) {
                    $code = pcntl_wexitstatus($status);
                } elseif (function_exists('pcntl_wifsignaled') && pcntl_wifsignaled($status)) {
                    $code = 128 + pcntl_wtermsig($status);
                }
                $this->setLastExitCode($serviceName, $code);
                @unlink($file);
                return null;
            }
        }

        if (function_exists('posix_kill') && !@posix_kill($pid, 0)) {
            $this->setLastExitCode($serviceName, 0);
            @unlink($file);
            return null;
        }
        return $pid;
    }

    public function clearPid(string $serviceName): void
    {
        @unlink($this->pidFile($serviceName));
    }

    public function getLastExitCode(string $name): int
    {
        return (int) ($this->getServiceState($name)['last_exit_code'] ?? 0);
    }

    public function setLastExitCode(string $name, int $code): void
    {
        $this->setServiceState($name, ['last_exit_code' => $code]);
    }

    public function clearLastExitCode(string $name): void
    {
        $state = $this->loadState();
        if (isset($state[$name]) && array_key_exists('last_exit_code', $state[$name])) {
            unset($state[$name]['last_exit_code']);
            $this->saveState($state);
        }
    }

    public function saveComposePid(int $pid): void
    {
        Paths::ensureDirectory(dirname($this->composePidFile));
        file_put_contents($this->composePidFile, (string) $pid);
    }

    public function getComposePid(): ?int
    {
        if (!file_exists($this->composePidFile)) {
            return null;
        }
        $text = trim((string) @file_get_contents($this->composePidFile));
        if ($text === '' || preg_match('/^-?\d+$/', $text) !== 1) {
            @unlink($this->composePidFile);
            return null;
        }
        $pid = (int) $text;
        if (function_exists('posix_kill') && !@posix_kill($pid, 0)) {
            @unlink($this->composePidFile);
            return null;
        }
        return $pid;
    }

    public function clearComposePid(): void
    {
        @unlink($this->composePidFile);
    }

    public function getLogPath(string $serviceName): string
    {
        return $this->logsDir . '/' . $serviceName . '.log';
    }

    public function getVolumePath(string $volumeName): string
    {
        return $this->volumesDir . '/' . $volumeName;
    }

    public function getTmpfsPath(string $serviceName, string $containerPath): string
    {
        $digest = substr(sha1($containerPath), 0, 8);
        $trimmed = trim($containerPath, '/');
        $leaf = self::safePathComponent($trimmed === '' ? 'root' : str_replace('/', '_', $trimmed));
        return Paths::resolve(
            rtrim(sys_get_temp_dir(), '/') . '/compose-overlay/'
            . self::safePathComponent($this->projectName)
            . '/.tmpfs/'
            . self::safePathComponent($serviceName)
            . "/{$leaf}-{$digest}"
        );
    }

    public function getAnonymousVolumePath(string $serviceName, string $containerPath): string
    {
        $digest = substr(sha1($containerPath), 0, 8);
        $trimmed = trim($containerPath, '/');
        $leaf = self::safePathComponent($trimmed === '' ? 'root' : str_replace('/', '_', $trimmed));
        return $this->base . '/anonymous/' . self::safePathComponent($serviceName) . "/{$leaf}-{$digest}";
    }

    public function cleanupAnonymousVolumes(string $serviceName): void
    {
        $serviceDir = $this->base . '/anonymous/' . self::safePathComponent($serviceName);
        self::removeRecursive($serviceDir);
        @rmdir(dirname($serviceDir));
    }

    public function getHostsFile(): string
    {
        return $this->networkDir . '/hosts';
    }

    public function getResolvConfPath(string $serviceName): string
    {
        return $this->networkDir . '/' . self::safePathComponent($serviceName) . '.resolv.conf';
    }

    public static function safePathComponent(string $value): string
    {
        $safe = trim(preg_replace('/[^A-Za-z0-9._-]+/', '_', $value) ?? '', '._');
        if ($safe !== $value) {
            $digest = substr(sha1($value), 0, 8);
            $safe = ($safe !== '' ? $safe : 'tmpfs') . '-' . $digest;
        }
        return $safe !== '' ? $safe : 'tmpfs';
    }

    private function pidFile(string $serviceName): string
    {
        return $this->pidsDir . '/' . $serviceName . '.pid';
    }

    private static function removeRecursive(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::removeRecursive($path . '/' . $entry);
        }
        @rmdir($path);
    }
}
