<?php

declare(strict_types=1);

namespace DockerHandler\Log;

interface LogSink
{
    public function write(string $data): void;

    public function close(): void;
}
