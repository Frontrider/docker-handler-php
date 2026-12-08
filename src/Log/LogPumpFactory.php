<?php

declare(strict_types=1);

namespace DockerHandler\Log;

/**
 * Pick the log rotation implementation for the selected compose backend.
 *
 * When only udocker is available, the original Python log pump is used. For
 * Docker and custom backends the native PHP writer is used.
 */
final class LogPumpFactory
{
    public static function forBackend(
        string $backendKind,
        string $logPath,
        int|string $maxSize,
        int $backupCount,
        ?string $python = null,
    ): LogSink {
        if ($backendKind === 'udocker-compose') {
            return PythonLogPump::start($logPath, $maxSize, $backupCount, $python);
        }
        $bytes = is_int($maxSize) ? $maxSize : LogPump::parseSize($maxSize);
        return new RotatingWriter($logPath, $bytes, $backupCount);
    }
}
