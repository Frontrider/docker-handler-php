<?php

declare(strict_types=1);

namespace DockerHandler\Log;

use DockerHandler\Util\Executable;

/**
 * Locates and launches the bundled Python log pump.
 *
 * The udocker backend is Python-based, so compose-overlay keeps the original
 * log pump script and delegates log rotation to it whenever only udocker is
 * present. The native PHP RotatingWriter remains available for the Docker
 * backend and for applications that do not want a child process.
 */
final class PythonLogPump
{
    public static function scriptPath(): string
    {
        return dirname(__DIR__, 2) . '/resources/python/log_pump.py';
    }

    /**
     * @return list<string>
     */
    public static function command(
        string $logPath,
        int|string $maxSize,
        int $backupCount,
        ?string $python = null
    ): array {
        $python ??= self::findPython();
        return [
            $python,
            self::scriptPath(),
            $logPath,
            (string) $maxSize,
            (string) $backupCount,
        ];
    }

    public static function start(
        string $logPath,
        int|string $maxSize,
        int $backupCount,
        ?string $python = null,
        mixed $stdout = null,
        mixed $stderr = null,
    ): PythonLogPumpProcess {
        $script = self::scriptPath();
        if (!is_file($script)) {
            throw new \RuntimeException("the bundled Python log pump is missing: {$script}");
        }

        $command = self::command($logPath, $maxSize, $backupCount, $python);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => is_resource($stdout) ? $stdout : ['file', '/dev/null', 'a'],
            2 => is_resource($stderr) ? $stderr : ['file', '/dev/null', 'a'],
        ];

        $pipes = [];
        $process = @proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('could not start the Python log pump');
        }

        return new PythonLogPumpProcess($process, $pipes[0]);
    }

    public static function findPython(): string
    {
        $configured = getenv('PYTHON');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }
        foreach (['python3', 'python'] as $candidate) {
            $found = Executable::which($candidate);
            if ($found !== null) {
                return $found;
            }
        }
        throw new \RuntimeException(
            'the Python log pump needs python3 or python on PATH'
        );
    }
}
