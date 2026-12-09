<?php

declare(strict_types=1);

namespace DockerHandler\Backend;

use DockerHandler\Engine\UdockerCompose;
use DockerHandler\Exception\BackendError;
use DockerHandler\Project\Project;
use DockerHandler\Util\Process;
use DockerHandler\Util\ProcessResult;
use DockerHandler\Util\Shell;

final class ComposeRunner
{
    /** @var resource */
    private $stdout;

    /** @var resource */
    private $stderr;

    /**
     * @param null|callable(list<string>, string): int $executor
     * @param array<string, string>|null $environment
     */
    public function __construct(
        private readonly ComposeBackend $backend,
        private readonly Project $project,
        private readonly bool $dryRun = false,
        private readonly bool $verbose = false,
        mixed $stdout = null,
        mixed $stderr = null,
        private readonly mixed $executor = null,
        private readonly ?array $environment = null,
    ) {
        $this->stdout = is_resource($stdout) ? $stdout : STDOUT;
        $this->stderr = is_resource($stderr) ? $stderr : STDERR;
    }

    /**
     * @param list<string> $actionArgs
     * @return list<string>
     */
    public function build(array $actionArgs): array
    {
        return [
            ...$this->backend->command,
            ...ComposeCommand::composeGlobalArgs($this->project),
            ...$actionArgs,
        ];
    }

    /**
     * @param list<string> $actionArgs
     */
    public function run(array $actionArgs): int
    {
        if ($this->backend->kind === 'udocker-compose') {
            return $this->runUdockerEngine($actionArgs);
        }

        $argv = $this->build($actionArgs);
        if ($this->dryRun) {
            $this->write($this->stdout, Shell::join($argv) . "\n");
            return 0;
        }

        if ($this->verbose) {
            $this->write($this->stderr, '+ ' . Shell::join($argv) . "\n");
        }

        try {
            $code = $this->execute($argv);
        } catch (BackendError $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new BackendError(
                "failed to run '{$argv[0]}': {$error->getMessage()}",
                0,
                $error
            );
        }

        return $code < 0 ? 128 - $code : $code;
    }

    /**
     * Run a compose action and return its stdout/stderr without streaming it.
     *
     * @param list<string> $actionArgs
     */
    public function capture(array $actionArgs): ProcessResult
    {
        $argv = $this->build($actionArgs);
        if ($this->dryRun) {
            return new ProcessResult(0, Shell::join($argv) . "\n");
        }
        if ($this->verbose) {
            $this->write($this->stderr, '+ ' . Shell::join($argv) . "\n");
        }
        if (is_callable($this->executor)) {
            $result = ($this->executor)($argv, $this->project->directory);
            return $result instanceof ProcessResult
                ? $result
                : new ProcessResult((int) $result);
        }

        try {
            $result = Process::run($argv, $this->project->directory, $this->processEnvironment(), true);
        } catch (BackendError $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new BackendError(
                "failed to run '{$argv[0]}': {$error->getMessage()}",
                0,
                $error
            );
        }
        return $result;
    }

    /**
     * Stream a compose action's output through a callback.
     *
     * @param list<string> $actionArgs
     * @param callable(string, bool): void $onChunk Receives the chunk and whether it came from stderr.
     * @param null|callable(): bool $shouldStop
     */
    public function stream(array $actionArgs, callable $onChunk, ?callable $shouldStop = null): int
    {
        $argv = $this->build($actionArgs);
        if ($this->dryRun) {
            $this->write($this->stdout, Shell::join($argv) . "\n");
            return 0;
        }
        if ($this->verbose) {
            $this->write($this->stderr, '+ ' . Shell::join($argv) . "\n");
        }

        $process = @proc_open(
            $argv,
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $this->project->directory,
            $this->processEnvironment()
        );
        if (!is_resource($process)) {
            throw new BackendError("failed to run '{$argv[0]}'");
        }

        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }

        $terminated = false;
        try {
            while (true) {
                if (!$terminated && $shouldStop !== null && $shouldStop()) {
                    @proc_terminate($process);
                    $terminated = true;
                }

                $read = [];
                foreach ([1, 2] as $index) {
                    if (isset($pipes[$index]) && !feof($pipes[$index])) {
                        $read[] = $pipes[$index];
                    }
                }
                if ($read === []) {
                    $status = proc_get_status($process);
                    if (!($status['running'] ?? false)) {
                        break;
                    }
                    usleep(50_000);
                    continue;
                }

                $write = null;
                $except = null;
                $ready = @stream_select($read, $write, $except, 0, 200_000);
                if ($ready === false) {
                    break;
                }
                foreach ($read as $pipe) {
                    $chunk = fread($pipe, 65536);
                    if ($chunk === false || $chunk === '') {
                        continue;
                    }
                    $onChunk($chunk, $pipe === ($pipes[2] ?? null));
                }

                $status = proc_get_status($process);
                if (!($status['running'] ?? false)) {
                    foreach ([1, 2] as $index) {
                        if (isset($pipes[$index]) && !feof($pipes[$index])) {
                            $chunk = stream_get_contents($pipes[$index]);
                            if (is_string($chunk) && $chunk !== '') {
                                $onChunk($chunk, $index === 2);
                            }
                        }
                    }
                    break;
                }
            }
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            $status = proc_get_status($process);
            $code = (int) ($status['exitcode'] ?? -1);
            $closed = proc_close($process);
            if ($code === -1) {
                $code = $closed;
            }
        }

        return $terminated ? 0 : $code;
    }

    /**
     * Execute the PHP udocker engine in-process.
     *
     * @param list<string> $actionArgs
     */
    private function runUdockerEngine(array $actionArgs): int
    {
        $display = trim('udocker-compose ' . Shell::join($actionArgs));
        if ($this->dryRun) {
            $this->write($this->stdout, $display . "\n");
            return 0;
        }
        if ($this->verbose) {
            $this->write($this->stderr, '+ ' . $display . "\n");
        }

        try {
            $engine = new UdockerCompose(
                $this->project->composeFiles(),
                $this->project->projectName,
                null,
                $this->project->envFile !== null ? [$this->project->envFile] : null,
                $this->project->directory
            );

            $command = array_shift($actionArgs);
            if ($command === 'up') {
                $services = [];
                $detach = true;
                $removeOrphans = false;
                for ($i = 0; $i < count($actionArgs); $i++) {
                    $arg = $actionArgs[$i];
                    if ($arg === '--attach') {
                        $detach = false;
                    } elseif ($arg === '--remove-orphans') {
                        $removeOrphans = true;
                    } elseif ($arg === '--wait-timeout' || $arg === '--scale') {
                        $i++;
                    } elseif (str_starts_with($arg, '-')) {
                        continue;
                    } else {
                        $services[] = $arg;
                    }
                }
                return $engine->cmdUp($services !== [] ? $services : null, $detach, false, $removeOrphans);
            }

            if ($command === 'down') {
                $volumes = false;
                $removeImages = false;
                for ($i = 0; $i < count($actionArgs); $i++) {
                    $arg = $actionArgs[$i];
                    if ($arg === '--volumes') {
                        $volumes = true;
                    } elseif ($arg === '--rmi') {
                        $value = $actionArgs[$i + 1] ?? '';
                        $removeImages = in_array($value, ['all', 'local'], true);
                        $i++;
                    } elseif ($arg === '--timeout') {
                        $i++;
                    }
                }
                return $engine->cmdDown($volumes, null, true, $removeImages);
            }

            throw new BackendError(
                "udocker-compose backend does not support '{$command}'"
            );
        } catch (BackendError $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new BackendError($error->getMessage(), 0, $error);
        }
    }

    /**
     * @param list<string> $argv
     */
    protected function execute(array $argv): int
    {
        if (is_callable($this->executor)) {
            return ($this->executor)($argv, $this->project->directory);
        }
        $result = Process::run($argv, $this->project->directory, $this->processEnvironment());
        return $result->exitCode;
    }

    /**
     * @return array<string, string>|null
     */
    private function processEnvironment(): ?array
    {
        if ($this->environment === null || $this->environment === []) {
            return null;
        }
        $current = getenv();
        $current = is_array($current) ? $current : [];
        return array_map('strval', array_merge($current, $this->environment));
    }

    /**
     * @param resource $stream
     */
    private function write(mixed $stream, string $text): void
    {
        fwrite($stream, $text);
        fflush($stream);
    }
}
