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
