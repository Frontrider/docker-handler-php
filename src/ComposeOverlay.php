<?php

declare(strict_types=1);

namespace DockerHandler;

use DockerHandler\Backend\BackendResolver;
use DockerHandler\Backend\ComposeBackend;
use DockerHandler\Backend\ComposeCommand;
use DockerHandler\Backend\ComposeRunner;
use DockerHandler\Backend\DownOptions;
use DockerHandler\Backend\UpOptions;
use DockerHandler\Caddy\Caddy;
use DockerHandler\Caddy\CaddyPlan;
use DockerHandler\Data\DataDirectory;
use DockerHandler\Engine\UdockerCompose;
use DockerHandler\Project\Project;
use DockerHandler\Project\ProjectResolver;
use DockerHandler\Runtime\ServiceStatus;
use DockerHandler\Secrets\SecretManager;
use DockerHandler\Stats\ContainersReport;
use DockerHandler\Stats\ContainerStats;
use DockerHandler\Stats\MachineUsage;
use DockerHandler\Stats\StatsCollector;
use DockerHandler\Volumes\VolumeManager;
use DockerHandler\Util\Paths;
use DockerHandler\Util\ProcessResult;

/**
 * Backend-agnostic library facade for compose projects.
 *
 * The public API is a set of typed function calls. Callers do not pass command
 * strings and do not need to know whether Docker Compose or udocker is used.
 */
final class ComposeOverlay
{
    public readonly Project $project;
    public readonly ComposeBackend $composeBackend;
    public readonly string $dataDir;

    /** @var list<string> */
    private array $profiles;

    /** @var array<string, string> */
    private array $environment;

    private ?ComposeRunner $runner = null;
    private ?UdockerCompose $engine = null;
    private ?CaddyPlan $caddyPlan = null;

    /**
     * @param list<string>|null $profiles
     */
    public function __construct(
        ?string $projectDirectory = null,
        ?string $composeFile = null,
        ?string $projectName = null,
        ?array $profiles = null,
        ?string $envFile = null,
        ?string $backend = null,
        ?string $dataDir = null,
        private readonly ?string $caddyFile = null,
        ?ComposeBackend $composeBackend = null,
        private readonly mixed $executor = null,
        ?UdockerCompose $engine = null,
        ?array $environment = null,
    ) {
        $this->environment = array_map('strval', $environment ?? []);
        $this->project = $this->withEnvironment(fn (): Project => ProjectResolver::resolveProject(
            $projectDirectory ?? Paths::cwd(),
            $composeFile,
            null,
            $projectName,
            $envFile
        ));
        $this->composeBackend = $composeBackend ?? $this->withEnvironment(
            fn (): ComposeBackend => BackendResolver::resolveBackend($backend)
        );
        $this->dataDir = DataDirectory::resolveDataDir($dataDir);
        $this->profiles = $profiles ?? [];
        $this->engine = $engine;
    }

    public function backendKind(): string
    {
        return $this->composeBackend->kind;
    }

    public function up(?UpOptions $options = null): bool
    {
        $options ??= new UpOptions();
        $this->prepare();

        if ($this->isUdocker()) {
            return $this->engine()->cmdUp(
                $options->services !== [] ? $options->services : null,
                !$options->attach,
                false,
                $options->removeOrphans
            ) === 0;
        }

        return $this->runCompose(ComposeCommand::buildUpArgv($this->project, $options));
    }

    public function down(?DownOptions $options = null): bool
    {
        $options ??= new DownOptions();

        if ($this->isUdocker()) {
            return $this->engine()->cmdDown(
                $options->volumes,
                null,
                true,
                in_array($options->rmi, ['all', 'local'], true)
            ) === 0;
        }

        return $this->runCompose(ComposeCommand::buildDownArgv($this->project, $options));
    }

    /**
     * @param list<string>|null $services
     */
    public function start(?array $services = null, bool $noDeps = false): bool
    {
        if ($this->isUdocker()) {
            return $this->engine()->cmdStart($services, $noDeps) === 0;
        }

        $args = ['start'];
        if ($noDeps) {
            $args[] = '--no-deps';
        }
        return $this->runCompose([...$args, ...($services ?? [])]);
    }

    /**
     * @param list<string>|null $services
     */
    public function stop(?array $services = null): bool
    {
        return $this->isUdocker()
            ? $this->engine()->cmdStop($services) === 0
            : $this->runCompose(['stop', ...($services ?? [])]);
    }

    /**
     * @param list<string>|null $services
     */
    public function restart(?array $services = null): bool
    {
        return $this->isUdocker()
            ? $this->engine()->cmdRestart($services) === 0
            : $this->runCompose(['restart', ...($services ?? [])]);
    }

    /**
     * @param list<string>|null $services
     */
    public function create(?array $services = null): bool
    {
        return $this->isUdocker()
            ? $this->engine()->cmdCreate($services) === 0
            : $this->runCompose(['create', ...($services ?? [])]);
    }

    /**
     * @param list<string>|null $services
     */
    public function remove(?array $services = null, bool $force = false, bool $volumes = false): bool
    {
        if ($this->isUdocker()) {
            return $this->engine()->cmdRm(
                $services,
                $force,
                $force,
                $volumes
            ) === 0;
        }

        $args = ['rm'];
        if ($force) {
            $args[] = '--stop';
            $args[] = '--force';
        }
        if ($volumes) {
            $args[] = '--volumes';
        }
        return $this->runCompose([...$args, ...($services ?? [])]);
    }

    /**
     * @param list<string>|null $services
     */
    public function pause(?array $services = null): bool
    {
        return $this->isUdocker()
            ? $this->engine()->cmdPause($services) === 0
            : $this->runCompose(['pause', ...($services ?? [])]);
    }

    /**
     * @param list<string>|null $services
     */
    public function unpause(?array $services = null): bool
    {
        return $this->isUdocker()
            ? $this->engine()->cmdUnpause($services) === 0
            : $this->runCompose(['unpause', ...($services ?? [])]);
    }

    /**
     * @param list<string>|null $services
     */
    public function kill(?array $services = null, string $signal = 'SIGKILL'): bool
    {
        if ($this->isUdocker()) {
            return $this->engine()->cmdKill($services, $signal) === 0;
        }

        return $this->runCompose([
            'kill',
            '--signal',
            $signal,
            ...($services ?? []),
        ]);
    }

    /**
     * @param list<string>|null $services
     */
    public function pull(?array $services = null, bool $ignoreFailures = false): bool
    {
        if ($this->isUdocker()) {
            return $this->engine()->cmdPull($services, $ignoreFailures) === 0;
        }

        $args = ['pull'];
        if ($ignoreFailures) {
            $args[] = '--ignore-pull-failures';
        }
        return $this->runCompose([...$args, ...($services ?? [])]);
    }

    /**
     * @param list<string> $command
     */
    public function execute(string $service, array $command): bool
    {
        return $this->isUdocker()
            ? $this->engine()->cmdExec($service, $command) === 0
            : $this->runCompose(['exec', $service, ...$command]);
    }

    /**
     * @param list<string> $command
     */
    public function runOnce(string $service, array $command, bool $remove = true): bool
    {
        if ($this->isUdocker()) {
            return $this->engine()->cmdRun($service, $command, $remove) === 0;
        }

        $args = ['run'];
        if ($remove) {
            $args[] = '--rm';
        }
        return $this->runCompose([...$args, $service, ...$command]);
    }

    public function copy(string $source, string $destination): bool
    {
        return $this->isUdocker()
            ? $this->engine()->cmdCp($source, $destination) === 0
            : $this->runCompose(['cp', $source, $destination]);
    }

    /**
     * @param list<string>|null $services
     * @return array<string, ServiceStatus>
     */
    public function getServices(?array $services = null): array
    {
        $known = $this->serviceNames();
        $wanted = $services ?? $known;
        foreach ($wanted as $service) {
            if (!in_array($service, $known, true)) {
                throw new \InvalidArgumentException("Unknown service: '{$service}'");
            }
        }
        if ($this->isUdocker()) {
            return $this->udockerStatuses($wanted);
        }
        return $this->dockerStatuses($wanted);
    }

    public function getStatus(string $service): ServiceStatus
    {
        return $this->getServices([$service])[$service];
    }

    public function getLogs(string $service, int $tail = 50): string
    {
        if ($this->isUdocker()) {
            ob_start();
            try {
                $this->engine()->cmdLogs([$service], false, $tail);
                return (string) ob_get_clean();
            } catch (\Throwable $error) {
                ob_end_clean();
                throw $error;
            }
        }

        $result = $this->captureCompose([
            'logs',
            '--no-color',
            '--tail',
            (string) $tail,
            $service,
        ]);
        return $result->stdout . $result->stderr;
    }

    /**
     * Follow service logs and invoke a callback for each line.
     *
     * @param callable(string, ?string): void $onLine Receives the line and service name when known.
     * @param list<string>|null $services
     * @param null|callable(): bool $shouldStop
     */
    public function followLogs(
        callable $onLine,
        ?array $services = null,
        int $tail = 50,
        ?callable $shouldStop = null
    ): bool {
        if ($this->isUdocker()) {
            return $this->followUdockerLogs($onLine, $services, $tail, $shouldStop);
        }

        $buffer = '';
        $code = $this->runner()->stream(
            [
                'logs',
                '--no-color',
                '--follow',
                '--tail',
                (string) $tail,
                ...($services ?? []),
            ],
            static function (string $chunk, bool $stderr) use (&$buffer, $onLine): void {
                $buffer .= $chunk;
                while (($position = strpos($buffer, "\n")) !== false) {
                    $line = substr($buffer, 0, $position);
                    $buffer = substr($buffer, $position + 1);
                    $onLine($line, null);
                }
            },
            $shouldStop
        );
        if ($buffer !== '') {
            $onLine($buffer, null);
        }

        return $code === 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        return $this->withEnvironment(
            fn (): array => ProjectResolver::loadComposeDocument($this->project)
        );
    }

    /**
     * @return list<string>
     */
    public function getImages(): array
    {
        $images = [];
        foreach ($this->getConfig()['services'] ?? [] as $service) {
            $image = is_array($service) ? ($service['image'] ?? null) : null;
            if (is_string($image) && $image !== '') {
                $images[$image] = true;
            }
        }
        return array_keys($images);
    }

    /**
     * @return list<mixed>
     */
    public function getPorts(string $service): array
    {
        $services = $this->getConfig()['services'] ?? [];
        $definition = $services[$service] ?? null;
        if (!is_array($definition)) {
            throw new \InvalidArgumentException("Unknown service: '{$service}'");
        }
        $ports = $definition['ports'] ?? [];
        return is_array($ports) ? array_values($ports) : [];
    }

    /**
     * @param list<string> $services
     */
    public function getContainers(array $services = []): ContainersReport
    {
        return $this->withEnvironment(fn (): ContainersReport => StatsCollector::collectContainers(
            $this->project,
            $this->composeBackend,
            $services
        ));
    }

    /**
     * Bulk stats for every selected container, fetched in one runtime call
     * where the backend supports it.
     *
     * @param list<string> $services
     * @return array<string, ContainerStats>
     */
    public function getStats(array $services = []): array
    {
        $report = $this->getContainers($services);
        $containers = [];
        foreach ($report->containers as $info) {
            $containers[] = $info->container ?? $info->service;
        }

        return $this->withEnvironment(fn (): array => StatsCollector::collectContainerStatsBulk(
            $containers,
            $this->composeBackend
        ));
    }

    public function getMachineUsage(): MachineUsage
    {
        return StatsCollector::collectMachineUsage();
    }

    public function caddyConfig(?string $target = null): CaddyPlan
    {
        $target ??= $this->caddyFile;
        if ($target === null) {
            throw new \InvalidArgumentException('No Caddyfile target was configured');
        }
        return $this->caddyPlan = $this->withEnvironment(
            fn (): CaddyPlan => Caddy::prepareCaddyConfig($this->project, $target)
        );
    }

    private function isUdocker(): bool
    {
        return $this->composeBackend->kind === 'udocker-compose';
    }

    /**
     * @return list<string>
     */
    private function serviceNames(): array
    {
        return array_keys($this->getConfig()['services'] ?? []);
    }

    /**
     * @param callable(string, ?string): void $onLine
     * @param list<string>|null $services
     * @param null|callable(): bool $shouldStop
     */
    private function followUdockerLogs(
        callable $onLine,
        ?array $services,
        int $tail,
        ?callable $shouldStop
    ): bool {
        $names = $services ?? $this->serviceNames();
        $engine = $this->engine();
        $paths = [];
        $offsets = [];
        $buffers = [];

        foreach ($names as $service) {
            $path = $engine->state->getLogPath($service);
            $paths[$service] = $path;
            $buffers[$service] = '';
            $offsets[$service] = 0;
            if (!is_file($path)) {
                continue;
            }
            $lines = file($path, FILE_IGNORE_NEW_LINES) ?: [];
            if ($tail > 0) {
                foreach (array_slice($lines, -$tail) as $line) {
                    $onLine($line, $service);
                }
            }
            $offsets[$service] = (int) filesize($path);
        }

        while ($shouldStop === null || !$shouldStop()) {
            foreach ($paths as $service => $path) {
                clearstatcache(true, $path);
                $size = @filesize($path);
                if (!is_int($size)) {
                    continue;
                }
                if ($size < $offsets[$service]) {
                    $offsets[$service] = 0;
                    $buffers[$service] = '';
                }
                if ($size === $offsets[$service]) {
                    continue;
                }

                $handle = @fopen($path, 'rb');
                if ($handle === false) {
                    continue;
                }
                fseek($handle, $offsets[$service]);
                $chunk = stream_get_contents($handle);
                fclose($handle);
                if (!is_string($chunk) || $chunk === '') {
                    continue;
                }
                $offsets[$service] = $size;
                $buffers[$service] .= $chunk;
                while (($position = strpos($buffers[$service], "\n")) !== false) {
                    $line = substr($buffers[$service], 0, $position);
                    $buffers[$service] = substr($buffers[$service], $position + 1);
                    $onLine($line, $service);
                }
            }
            usleep(250_000);
        }

        return true;
    }

    private function runCompose(array $args): bool
    {
        return $this->runner()->run($args) === 0;
    }

    private function captureCompose(array $args): ProcessResult
    {
        return $this->runner()->capture($args);
    }

    /**
     * @param list<string> $services
     * @return array<string, ServiceStatus>
     */
    private function dockerStatuses(array $services): array
    {
        $result = $this->captureCompose([
            'ps',
            '--all',
            '--format',
            'json',
            ...$services,
        ]);

        $rows = json_decode(trim($result->stdout), true);
        if (!is_array($rows) || !array_is_list($rows)) {
            return $this->dockerStatusesFallback($services);
        }

        $byName = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = (string) ($row['Service'] ?? '');
            if ($name === '' && isset($row['Name'])) {
                $container = (string) $row['Name'];
                $position = strrpos($container, '-');
                $name = $position === false ? $container : substr($container, 0, $position);
            }
            if ($name === '') {
                continue;
            }
            $state = strtolower((string) ($row['State'] ?? $row['Status'] ?? 'unknown'));
            $byName[$name] = new ServiceStatus(
                name: $name,
                container: isset($row['Name']) ? (string) $row['Name'] : null,
                status: $state,
                pid: null,
            );
        }

        $statuses = [];
        foreach ($services as $service) {
            $statuses[$service] = $byName[$service]
                ?? new ServiceStatus($service, null, 'not created');
        }
        return $statuses;
    }

    /**
     * @param list<string> $services
     * @return array<string, ServiceStatus>
     */
    private function dockerStatusesFallback(array $services): array
    {
        $all = $this->captureCompose(['ps', '--all', '--services', ...$services]);
        $running = $this->captureCompose(['ps', '--services', '--filter', 'status=running', ...$services]);
        $allNames = array_filter(array_map('trim', preg_split('/\R/', $all->stdout) ?: []));
        $runningNames = array_filter(array_map('trim', preg_split('/\R/', $running->stdout) ?: []));

        $statuses = [];
        foreach ($services as $service) {
            if (in_array($service, $runningNames, true)) {
                $status = 'running';
            } elseif (in_array($service, $allNames, true)) {
                $status = 'stopped';
            } else {
                $status = 'not created';
            }
            $statuses[$service] = new ServiceStatus($service, null, $status);
        }
        return $statuses;
    }

    /**
     * @param list<string> $services
     * @return array<string, ServiceStatus>
     */
    private function udockerStatuses(array $services): array
    {
        $engine = $this->engine();
        $statuses = [];
        foreach ($services as $service) {
            $pid = $engine->state->getPid($service);
            $state = $engine->state->getServiceState($service);
            $status = $pid !== null ? 'running' : (string) ($state['status'] ?? 'not created');
            $container = $engine->config->services[$service]['container_name'] ?? null;
            $statuses[$service] = new ServiceStatus(
                name: $service,
                container: is_string($container) ? $container : null,
                status: $status,
                pid: $pid,
            );
        }
        return $statuses;
    }

    /**
     * Runtime-specific preparation is deliberately internal.
     */
    private function prepare(): void
    {
        $this->withEnvironment(function (): void {
            if ($this->caddyFile !== null) {
                $this->caddyConfig($this->caddyFile);
            }
            if (!$this->isUdocker()) {
                return;
            }

            VolumeManager::prepareVolumeLinks($this->project, $this->dataDir);
            SecretManager::prepareSecretFiles($this->project, $this->dataDir);
        });
    }

    private function runner(): ComposeRunner
    {
        return $this->runner ??= new ComposeRunner(
            $this->composeBackend,
            $this->project,
            executor: $this->executor,
            environment: $this->environment,
        );
    }

    /**
     * Run compose-model reads and udocker calls with the facade's environment.
     */
    private function withEnvironment(callable $callback): mixed
    {
        if ($this->environment === []) {
            return $callback();
        }

        $previous = [];
        foreach ($this->environment as $name => $value) {
            $previous[$name] = getenv($name);
            putenv("{$name}={$value}");
        }

        try {
            return $callback();
        } finally {
            foreach ($previous as $name => $value) {
                $value === false
                    ? putenv($name)
                    : putenv("{$name}={$value}");
            }
        }
    }

    private function engine(): UdockerCompose
    {
        return $this->engine ??= $this->withEnvironment(
            fn (): UdockerCompose => new UdockerCompose(
                $this->project->composeFiles(),
                $this->project->projectName,
                $this->profiles,
                $this->project->envFile !== null ? [$this->project->envFile] : null,
                $this->project->directory
            )
        );
    }
}
