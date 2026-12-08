<?php

declare(strict_types=1);

namespace DockerHandler\Engine;

use DockerHandler\Util\Executable;
use DockerHandler\Util\Paths;
use DockerHandler\Util\Process;
use DockerHandler\Util\ProcessResult;
use DockerHandler\Util\Shell;

final class EngineRuntime
{
    public static function udockerBinary(): string
    {
        $configured = getenv('UDOCKER_COMPOSE_UDOCKER');
        return is_string($configured) && $configured !== '' ? $configured : 'udocker';
    }

    public static function execMode(): string
    {
        $configured = getenv('UDOCKER_COMPOSE_EXECMODE');
        return is_string($configured) && $configured !== '' ? $configured : 'P1';
    }

    public static function noColor(): bool
    {
        return in_array(strtolower((string) getenv('NO_COLOR')), ['1', 'true', 'yes'], true);
    }

    public static function info(string $message): void
    {
        echo self::noColor() ? "[+] {$message}\n" : "\033[32m[+]\033[0m {$message}\n";
    }

    public static function warn(string $message): void
    {
        $text = self::noColor() ? "[!] {$message}\n" : "\033[33m[!]\033[0m {$message}\n";
        fwrite(STDERR, $text);
    }

    public static function error(string $message): void
    {
        $text = self::noColor() ? "[-] {$message}\n" : "\033[31m[-]\033[0m {$message}\n";
        fwrite(STDERR, $text);
    }

    public static function debug(string $message): void
    {
        if (getenv('UDOCKER_COMPOSE_DEBUG')) {
            $text = self::noColor() ? "[D] {$message}\n" : "\033[36m[D]\033[0m {$message}\n";
            fwrite(STDERR, $text);
        }
    }

    /**
     * @param list<string> $argv
     */
    public static function run(
        array $argv,
        ?string $cwd = null,
        bool $capture = false,
        ?float $timeout = null
    ): ProcessResult {
        self::debug('exec: ' . Shell::join($argv));
        try {
            return Process::run($argv, $cwd, null, $capture, $timeout);
        } catch (\Throwable $error) {
            throw new \RuntimeException("could not run {$argv[0]}: {$error->getMessage()}", 0, $error);
        }
    }

    /**
     * @param list<string> $args
     */
    public static function udocker(array $args, bool $capture = false): ProcessResult
    {
        return self::run([self::udockerBinary(), ...$args], null, $capture);
    }

    public static function findComposeFile(string $directory = '.'): ?string
    {
        foreach (['docker-compose.yml', 'docker-compose.yaml', 'compose.yml', 'compose.yaml'] as $name) {
            $candidate = rtrim($directory, '/') . '/' . $name;
            if (file_exists($candidate)) {
                return $candidate;
            }
        }
        return null;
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

    public static function removeRecursive(string $path): void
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

    public static function copyTree(string $source, string $target): void
    {
        if (is_link($source)) {
            $link = readlink($source);
            if ($link !== false) {
                @symlink($link, $target);
            }
            return;
        }
        if (is_dir($source)) {
            Paths::ensureDirectory($target);
            foreach (scandir($source) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                self::copyTree($source . '/' . $entry, $target . '/' . $entry);
            }
            return;
        }
        @copy($source, $target);
    }

    public static function signalNumber(mixed $name): int
    {
        if (is_int($name)) {
            return $name;
        }
        $name = strtoupper((string) $name);
        if (!str_starts_with($name, 'SIG')) {
            $name = 'SIG' . $name;
        }
        $signal = constant($name);
        return is_int($signal) ? $signal : 15;
    }

    public static function whichPython(): string
    {
        return Executable::which('python3') ?? Executable::which('python') ?? 'python3';
    }

    public static function processAlive(int $pid): bool
    {
        if (function_exists('posix_kill')) {
            return @posix_kill($pid, 0);
        }
        return false;
    }

    public static function kill(int $pid, int $signal, bool $group = false): void
    {
        if (!function_exists('posix_kill')) {
            return;
        }
        $target = $pid;
        if ($group && function_exists('posix_getpgid')) {
            $processGroup = @posix_getpgid($pid);
            $ownGroup = @posix_getpgid(0);
            if (is_int($processGroup) && $processGroup > 0
                && $processGroup !== $ownGroup) {
                $target = -$processGroup;
            }
        }
        @posix_kill($target, $signal);
    }
}
