<?php

declare(strict_types=1);

namespace DockerHandler\Util;

final class Process
{
    /**
     * Run an argv array without a shell.
     *
     * @param list<string> $argv
     * @param array<string, string>|null $env
     */
    public static function run(
        array $argv,
        ?string $cwd = null,
        ?array $env = null,
        bool $capture = false,
        ?float $timeout = null,
        mixed $stdin = null,
        mixed $stdout = null,
        mixed $stderr = null,
    ): ProcessResult {
        $descriptors = $capture
            ? [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ]
            : [
                0 => $stdin ?? STDIN,
                1 => $stdout ?? STDOUT,
                2 => $stderr ?? STDERR,
            ];

        $pipes = [];
        $process = @proc_open($argv, $descriptors, $pipes, $cwd, $env);
        if (!is_resource($process)) {
            throw new \RuntimeException('failed to run ' . $argv[0]);
        }

        if (!$capture) {
            return self::wait($process);
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $out = '';
        $err = '';
        $deadline = $timeout === null ? null : microtime(true) + $timeout;

        while (true) {
            $read = [];
            if (!feof($pipes[1])) {
                $read[] = $pipes[1];
            }
            if (!feof($pipes[2])) {
                $read[] = $pipes[2];
            }
            if ($read === []) {
                break;
            }

            $wait = 1;
            if ($deadline !== null) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0) {
                    proc_terminate($process);
                    break;
                }
                $wait = max(0, min(1, $remaining));
            }

            $write = null;
            $except = null;
            $seconds = (int) $wait;
            $micros = (int) (($wait - $seconds) * 1_000_000);
            $ready = @stream_select($read, $write, $except, $seconds, $micros);
            if ($ready === false) {
                break;
            }
            foreach ($read as $stream) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || $chunk === '') {
                    continue;
                }
                if ($stream === $pipes[1]) {
                    $out .= $chunk;
                } else {
                    $err .= $chunk;
                }
            }
        }

        $out .= stream_get_contents($pipes[1]) ?: '';
        $err .= stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);

        $result = self::wait($process, $out, $err);
        return $result;
    }

    private static function wait(mixed $process, string $out = '', string $err = ''): ProcessResult
    {
        $status = proc_get_status($process);
        while ($status['running'] ?? false) {
            usleep(1000);
            $status = proc_get_status($process);
        }

        $exitCode = (int) ($status['exitcode'] ?? -1);
        $signaled = (bool) ($status['signaled'] ?? false);
        $termSignal = isset($status['termsig']) ? (int) $status['termsig'] : null;
        $closed = proc_close($process);
        if ($exitCode === -1) {
            $exitCode = $closed;
        }
        if ($signaled && $termSignal !== null) {
            $exitCode = 128 + $termSignal;
        }

        return new ProcessResult($exitCode, $out, $err, $signaled, $termSignal);
    }
}
