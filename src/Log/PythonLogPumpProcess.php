<?php

declare(strict_types=1);

namespace DockerHandler\Log;

final class PythonLogPumpProcess implements LogSink
{
    /** @var resource|null */
    private $process;

    /** @var resource|null */
    private $stdin;

    /**
     * @param resource $process
     * @param resource $stdin
     */
    public function __construct(mixed $process, mixed $stdin)
    {
        $this->process = $process;
        $this->stdin = $stdin;
    }

    public function write(string $data): void
    {
        if (!is_resource($this->stdin)) {
            return;
        }
        fwrite($this->stdin, $data);
        fflush($this->stdin);
    }

    public function close(): void
    {
        $this->closeInput();
        $this->stop();
    }

    public function closeInput(): void
    {
        if (is_resource($this->stdin)) {
            @fclose($this->stdin);
        }
        $this->stdin = null;
    }

    public function isRunning(): bool
    {
        if (!is_resource($this->process)) {
            return false;
        }
        $status = proc_get_status($this->process);
        return (bool) ($status['running'] ?? false);
    }

    public function stop(float $timeout = 0.25): void
    {
        if (!is_resource($this->process)) {
            return;
        }

        $deadline = microtime(true) + max(0.0, $timeout);
        while (microtime(true) < $deadline) {
            if (!$this->isRunning()) {
                break;
            }
            usleep(20_000);
        }

        if ($this->isRunning()) {
            @proc_terminate($this->process);
        }
        @proc_close($this->process);
        $this->process = null;
    }
}
