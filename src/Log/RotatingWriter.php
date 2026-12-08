<?php

declare(strict_types=1);

namespace DockerHandler\Log;

use DockerHandler\Util\Paths;

final class RotatingWriter implements LogSink
{
    public function __construct(
        public readonly string $path,
        int $maxBytes,
        int $backupCount,
    ) {
        $this->maxBytes = max(1, $maxBytes);
        $this->backupCount = max(0, $backupCount);
        Paths::ensureDirectory(dirname($this->path));
    }

    private readonly int $maxBytes;
    private readonly int $backupCount;

    public function write(string $data): void
    {
        $offset = 0;
        $length = strlen($data);

        while ($offset < $length) {
            $size = @filesize($this->path);
            if ($size === false) {
                $size = 0;
            }
            if ($size >= $this->maxBytes) {
                $this->rotate();
                $size = 0;
            }

            $chunk = min($length - $offset, $this->maxBytes - $size);
            if ($chunk <= 0) {
                $this->rotate();
                continue;
            }

            $handle = @fopen($this->path, 'ab');
            if ($handle === false) {
                throw new \RuntimeException('cannot open log file: ' . $this->path);
            }
            fwrite($handle, substr($data, $offset, $chunk));
            fclose($handle);
            $offset += $chunk;
        }
    }

    public function close(): void
    {
    }

    public function rotate(): void
    {
        if ($this->backupCount <= 0) {
            @unlink($this->path);
            return;
        }

        $oldest = $this->path . '.' . $this->backupCount;
        @unlink($oldest);
        for ($index = $this->backupCount - 1; $index >= 1; $index--) {
            $source = $this->path . '.' . $index;
            $target = $this->path . '.' . ($index + 1);
            if (file_exists($source)) {
                @rename($source, $target);
            }
        }
        if (file_exists($this->path)) {
            @rename($this->path, $this->path . '.1');
        }
    }
}
