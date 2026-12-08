<?php

declare(strict_types=1);

namespace DockerHandler\Engine;

use DockerHandler\Exception\DependencyConditionError;
use DockerHandler\Exception\HealthCheckError;
use DockerHandler\Project\Project;
use DockerHandler\Project\ProjectResolver;
use DockerHandler\Util\Paths;
use DockerHandler\Util\Process;
use DockerHandler\Util\Shell;

final class UdockerCompose
{
    /** @var list<string> */
    public array $composeFiles = [];

    public readonly ComposeConfig $config;
    public readonly StateManager $state;
    public readonly NetworkManager $network;
    public readonly VolumeManager $volumes;
    public readonly ServiceManager $services;
    public readonly RestartSupervisor $supervisor;

    private bool $shutdownRequested = false;

    /**
     * @param list<string>|null $composeFiles
     * @param list<string>|null $profiles
     * @param list<string>|null $envFiles
     */
    public function __construct(
        ?array $composeFiles = null,
        ?string $projectName = null,
        ?array $profiles = null,
        ?array $envFiles = null,
        ?string $projectDirectory = null,
    ) {
        $baseDir = $projectDirectory !== null ? Paths::resolve($projectDirectory) : null;

        if ($composeFiles !== null && $composeFiles !== []) {
            foreach ($composeFiles as $file) {
                $path = Paths::expandUser($file);
                if ($baseDir !== null && !Paths::isAbsolute($path)) {
                    $path = $baseDir . '/' . $path;
                }
                $this->composeFiles[] = Paths::resolve($path);
            }
        } else {
            $configured = getenv('COMPOSE_FILE');
            if (is_string($configured) && $configured !== '') {
                foreach (explode(PATH_SEPARATOR, $configured) as $item) {
                    $item = trim($item);
                    if ($item === '') {
                        continue;
                    }
                    $path = Paths::expandUser($item);
                    if ($baseDir !== null && !Paths::isAbsolute($path)) {
                        $path = $baseDir . '/' . $path;
                    }
                    $this->composeFiles[] = Paths::resolve($path);
                }
            } else {
                $found = EngineRuntime::findComposeFile($baseDir ?? Paths::cwd());
                if ($found !== null) {
                    $this->composeFiles[] = Paths::resolve($found);
                }
            }
        }

        if ($this->composeFiles === []) {
            throw new \InvalidArgumentException(
                'Compose file not found. Supported filenames: docker-compose.yml, docker-compose.yaml, compose.yml, compose.yaml'
            );
        }
        foreach ($this->composeFiles as $file) {
            if (!is_file($file)) {
                throw new \InvalidArgumentException("Compose file(s) not found: {$file}");
            }
        }

        $project = new Project(
            directory: $baseDir ?? dirname($this->composeFiles[0]),
            composeFile: $this->composeFiles[0],
            composeFiles: $this->composeFiles
        );
        $this->composeFiles = array_values(array_unique(
            ProjectResolver::expandIncludes($project)->composeFiles()
        ));

        $this->config = new ComposeConfig(
            $this->composeFiles,
            $projectName,
            $profiles,
            $envFiles,
            $projectDirectory
        );
        $this->state = new StateManager($this->config->projectDir, $this->config->projectName);
        $this->network = new NetworkManager($this->state, $this->config);
        $this->volumes = new VolumeManager($this->state, $this->config);
        $this->services = new ServiceManager($this->config, $this->state, $this->network, $this->volumes);
        $this->supervisor = new RestartSupervisor($this->services, $this->config, $this->state);
    }

    /**
     * @param list<string>|null $services
     */
    public function cmdUp(
        ?array $services = null,
        bool $detach = false,
        bool $noRecreate = false,
        bool $removeOrphans = false,
        bool $abortOnContainerExit = false,
        ?string $exitCodeFrom = null,
        bool $noDeps = false,
    ): int {
        $this->state->init();
        $this->network->generateHostsFile();
        $this->volumes->ensureVolumes();

        $targets = $this->filterServices($services);
        $startup = $this->config->getStartupOrder();

        if ($noDeps) {
            $needed = array_fill_keys($targets, true);
        } else {
            $needed = [];
            foreach ($targets as $target) {
                $this->collectDependencies($target, $needed);
            }
        }
        $order = array_values(array_filter($startup, static fn (string $name): bool => isset($needed[$name])));

        if ($removeOrphans) {
            $this->removeOrphans();
        }

        EngineRuntime::info('Startup order: ' . implode(' -> ', $order));
        echo "\n";

        foreach ($order as $name) {
            if (!$noDeps) {
                $this->waitForDependencyConditions($name);
            }

            $service = $this->config->services[$name];
            if (!empty($service['build'])) {
                EngineRuntime::warn("Service '{$name}' uses build directive — udocker does not support building.");
                EngineRuntime::warn('  Please build the image on a machine with Docker and docker save, then import with udocker load.');
                if (empty($service['image'])) {
                    continue;
                }
            }

            if (!$this->services->create($name, !$noRecreate)) {
                EngineRuntime::error("Could not create the container for service '{$name}'");
                return 1;
            }

            $this->network->injectHostsToContainer((string) $service['container_name']);
            $this->services->start($name, $detach || count($order) > 1);
            $this->services->checkHealth($name);
            sleep(1);
            echo "\n";
        }

        if ($detach) {
            echo "\n";
            $this->printStatusTable($order);
            echo "\n";
            foreach ($order as $name) {
                foreach ($this->config->services[$name]['ports'] ?? [] as $port) {
                    EngineRuntime::info("  {$name}: http://localhost:{$port['host']}");
                }
            }
            return 0;
        }

        if (count($order) > 1) {
            $this->supervisor->start();
            echo "\n";
            $this->printStatusTable($order);
            echo "\n";
            EngineRuntime::info('Press Ctrl+C to stop all services');

            $exitCode = 0;
            while (!$this->shutdownRequested) {
                sleep(1);
                $exited = $this->exitedServices($order);
                if ($exited !== []) {
                    if ($abortOnContainerExit) {
                        $this->shutdownRequested = true;
                    }
                    if ($exitCodeFrom !== null && in_array($exitCodeFrom, $exited, true)) {
                        $exitCode = $this->state->getLastExitCode($exitCodeFrom);
                        break;
                    }
                }
            }
            $this->supervisor->stop();
            $this->cmdDown();
            return $exitCode;
        }

        if ($order === []) {
            return 0;
        }
        if ($exitCodeFrom !== null && $exitCodeFrom !== $order[0]) {
            EngineRuntime::warn("--exit-code-from service '{$exitCodeFrom}' is not in the selected services");
        }
        $ok = $this->services->start($order[0], false);
        if ($exitCodeFrom === $order[0]) {
            $last = $this->state->getLastExitCode($order[0]);
            if (!$ok && $last === 0) {
                return 1;
            }
            return $last;
        }
        return $ok ? 0 : 1;
    }

    public function cmdDown(
        bool $removeVolumes = false,
        ?array $services = null,
        bool $stopDaemon = true,
        bool $removeImages = false,
    ): int {
        $this->state->init();

        if ($stopDaemon) {
            $daemonPid = $this->state->getComposePid();
            if ($daemonPid !== null) {
                EngineRuntime::info("Stopping compose daemon (PID: {$daemonPid})");
                EngineRuntime::kill($daemonPid, 15, true);
                for ($i = 0; $i < 30 && $this->state->getComposePid() !== null; $i++) {
                    usleep(500_000);
                }
            }
        }

        $this->supervisor->stop();
        $order = $this->config->getStartupOrder();
        if ($services !== null && $services !== []) {
            $order = array_values(array_filter($order, static fn (string $name): bool => in_array($name, $services, true)));
        }

        foreach (array_reverse($order) as $name) {
            $this->services->remove($name);
        }

        if ($removeVolumes) {
            EngineRuntime::info('Removing named volumes...');
            foreach (array_keys($this->config->volumes) as $volumeName) {
                $path = $this->state->getVolumePath((string) $volumeName);
                if (is_dir($path)) {
                    EngineRuntime::removeRecursive($path);
                    EngineRuntime::info("  Removed: {$volumeName}");
                }
            }
        }

        if ($removeImages) {
            EngineRuntime::info('Removing images...');
            $seen = [];
            foreach ($order as $name) {
                $image = $this->config->services[$name]['image'] ?? null;
                if (is_string($image) && $image !== '' && !isset($seen[$image])) {
                    $seen[$image] = true;
                    EngineRuntime::udocker(['rmi', '-f', $image], false);
                }
            }
        }

        $this->state->clearComposePid();
        EngineRuntime::info('All services stopped and cleaned up');
        return 0;
    }

    /**
     * @param list<string>|null $services
     */
    public function cmdPs(?array $services = null): int
    {
        $this->printStatusTable($this->filterServices($services));
        return 0;
    }

    /**
     * @param list<string>|null $services
     */
    public function cmdPull(?array $services = null, bool $ignoreFailures = false): int
    {
        $failed = [];
        foreach ($this->filterServices($services) as $name) {
            if (!$this->services->pull($name, $ignoreFailures)) {
                $failed[] = $name;
            }
        }
        if ($failed !== [] && !$ignoreFailures) {
            return 1;
        }
        return 0;
    }

    /**
     * @param list<string>|null $services
     */
    public function cmdLogs(?array $services = null, bool $follow = false, int $tail = 50, bool $timestamps = false): int
    {
        $this->state->init();
        $names = $this->filterServices($services);

        if ($follow) {
            $files = [];
            foreach ($names as $name) {
                $path = $this->state->getLogPath($name);
                if (file_exists($path)) {
                    $files[] = $path;
                }
            }
            if ($files === []) {
                EngineRuntime::warn('No log files found');
                return 0;
            }
            $result = Process::run(['tail', '-F', '-n', (string) $tail, ...$files]);
            return $result->exitCode;
        }

        foreach ($names as $name) {
            $path = $this->state->getLogPath($name);
            if (!file_exists($path)) {
                EngineRuntime::warn("Service '{$name}' has no logs");
                continue;
            }
            echo "=== {$name} ===\n";
            foreach ($this->readLogHistory($name, $tail) as $line) {
                if ($timestamps) {
                    echo date('Y-m-d\TH:i:s') . " {$name} {$line}\n";
                } else {
                    echo $line . "\n";
                }
            }
            echo "\n";
        }
        return 0;
    }

    /**
     * @param list<string>|null $services
     */
    public function cmdRestart(?array $services = null): int
    {
        foreach ($this->filterServices($services) as $name) {
            $this->services->stop($name);
            sleep(1);
            $this->services->start($name, true);
        }
        return 0;
    }

    /**
     * @param list<string>|null $services
     */
    public function cmdStop(?array $services = null): int
    {
        foreach (array_reverse($this->filterServices($services)) as $name) {
            $this->services->stop($name);
        }
        return 0;
    }

    /**
     * @param list<string>|null $services
     */
    public function cmdStart(?array $services = null, bool $noDeps = false): int
    {
        $this->state->init();
        $this->network->generateHostsFile();
        $targets = $this->filterServices($services);
        if ($noDeps) {
            $names = $targets;
        } else {
            $needed = [];
            foreach ($targets as $target) {
                $this->collectDependencies($target, $needed);
            }
            $names = array_values(array_filter(
                $this->config->getStartupOrder(),
                static fn (string $name): bool => isset($needed[$name])
            ));
        }

        foreach ($names as $name) {
            $container = (string) $this->config->services[$name]['container_name'];
            if (EngineRuntime::udocker(['inspect', $container], true)->exitCode !== 0) {
                $this->services->create($name, false);
            }
            $this->network->injectHostsToContainer($container);
            $this->services->start($name, true);
        }
        return 0;
    }

    /**
     * @param list<string> $command
     */
    public function cmdExec(string $serviceName, array $command): int
    {
        if (!isset($this->config->services[$serviceName])) {
            EngineRuntime::error("Unknown service: '{$serviceName}'");
            return 1;
        }
        $container = (string) $this->config->services[$serviceName]['container_name'];
        $args = $this->services->buildRunArgs($serviceName);
        $result = Process::run([
            EngineRuntime::udockerBinary(),
            'run',
            ...$args,
            $container,
            ...$command,
        ]);
        return $result->exitCode;
    }

    /**
     * @param list<string> $command
     */
    public function cmdRun(string $serviceName, array $command, bool $rm = false): int
    {
        if (!isset($this->config->services[$serviceName])) {
            EngineRuntime::error("Unknown service: '{$serviceName}'");
            return 1;
        }
        $this->state->init();
        $this->network->generateHostsFile();
        $this->volumes->ensureVolumes();

        $service = $this->config->services[$serviceName];
        $tmpName = $service['container_name'] . '_run_' . time();
        EngineRuntime::udocker(['create', "--name={$tmpName}", (string) $service['image']], false);
        EngineRuntime::udocker(['setup', '--execmode=' . EngineRuntime::execMode(), $tmpName], false);
        $this->network->injectHostsToContainer($tmpName);

        $args = $this->services->buildRunArgs($serviceName);
        try {
            $result = Process::run([
                EngineRuntime::udockerBinary(),
                'run',
                ...$args,
                $tmpName,
                ...$command,
            ]);
            return $result->exitCode;
        } finally {
            if ($rm) {
                EngineRuntime::udocker(['rm', '-f', $tmpName], false);
            }
        }
    }

    /**
     * @param list<string>|null $services
     */
    public function cmdKill(?array $services = null, string $signalName = 'SIGKILL'): int
    {
        $signal = EngineRuntime::signalNumber($signalName);
        $names = $services !== null && $services !== [] ? $this->filterServices($services) : $this->config->getServiceNames();
        foreach ($names as $name) {
            $pid = $this->state->getPid($name);
            if ($pid !== null) {
                EngineRuntime::info("Sending {$signalName} to {$name} (PID: {$pid})");
                EngineRuntime::kill($pid, $signal, true);
                if ($signal === EngineRuntime::signalNumber('SIGKILL')) {
                    $this->state->clearPid($name);
                    $this->state->setServiceState($name, ['pid' => null, 'status' => 'stopped']);
                }
            } else {
                EngineRuntime::warn("Service '{$name}' is not running");
            }
        }
        return 0;
    }

    /**
     * @param list<string>|null $services
     */
    public function cmdTop(?array $services = null): int
    {
        $names = $services !== null && $services !== [] ? $this->filterServices($services) : $this->config->getServiceNames();
        foreach ($names as $name) {
            $pid = $this->state->getPid($name);
            if ($pid === null) {
                EngineRuntime::warn("Service '{$name}' is not running");
                continue;
            }
            echo "=== {$this->config->services[$name]['container_name']} (PID {$pid}) ===\n";
            Process::run(['ps', '-f', '--ppid', (string) $pid, '-p', (string) $pid]);
            echo "\n";
        }
        return 0;
    }

    public function cmdImages(): int
    {
        $seen = [];
        printf("%-40s %-15s\n", 'REPOSITORY', 'TAG');
        foreach ($this->config->getStartupOrder() as $name) {
            $image = $this->config->services[$name]['image'] ?? null;
            if (!is_string($image) || $image === '' || isset($seen[$image])) {
                continue;
            }
            $seen[$image] = true;
            $position = strrpos($image, ':');
            if ($position !== false) {
                $repo = substr($image, 0, $position);
                $tag = substr($image, $position + 1);
            } else {
                $repo = $image;
                $tag = 'latest';
            }
            printf("%-40s %-15s\n", $repo, $tag);
        }
        return 0;
    }

    public function cmdPort(string $serviceName, ?string $privatePort = null): int
    {
        if (!isset($this->config->services[$serviceName])) {
            EngineRuntime::error("Unknown service: '{$serviceName}'");
            return 1;
        }
        foreach ($this->config->services[$serviceName]['ports'] ?? [] as $port) {
            if ($privatePort !== null && $privatePort !== (string) $port['container']) {
                continue;
            }
            echo "{$port['host']}->{$port['container']}/{$port['protocol']}\n";
        }
        return 0;
    }

    public function cmdCp(string $source, string $destination): int
    {
        [$sourceService, $sourcePath] = $this->splitContainerPath($source);
        [$destinationService, $destinationPath] = $this->splitContainerPath($destination);

        if ($sourceService !== null && $destinationService !== null) {
            EngineRuntime::error('Copying between two containers is not supported');
            return 1;
        }
        if ($sourceService === null && $destinationService === null) {
            EngineRuntime::error('At least one path must be inside a container (use SERVICE:PATH)');
            return 1;
        }

        $serviceName = $sourceService ?? $destinationService;
        $direction = $sourceService !== null ? 'from' : 'to';
        if (!isset($this->config->services[$serviceName])) {
            EngineRuntime::error("Unknown service: '{$serviceName}'");
            return 1;
        }
        $container = (string) $this->config->services[$serviceName]['container_name'];
        $inspect = EngineRuntime::udocker(['inspect', '-p', $container], true);
        if ($inspect->exitCode !== 0 || trim($inspect->stdout) === '') {
            EngineRuntime::error("Container '{$container}' not found");
            return 1;
        }
        $rootfs = trim($inspect->stdout);

        if ($direction === 'from') {
            $from = rtrim($rootfs, '/') . '/' . ltrim($sourcePath, '/');
            $to = $destinationPath;
            if (!file_exists($from)) {
                EngineRuntime::error("Source path not found in container: {$source}");
                return 1;
            }
            if (is_dir($from)) {
                EngineRuntime::copyTree($from, is_dir($to) ? $to . '/' . basename($from) : $to);
            } else {
                if (is_dir($to)) {
                    $to = rtrim($to, '/') . '/' . basename($from);
                }
                copy($from, $to);
            }
        } else {
            $from = $sourcePath;
            $to = rtrim($rootfs, '/') . '/' . ltrim($destinationPath, '/');
            if (!file_exists($from)) {
                EngineRuntime::error("Source path not found: {$source}");
                return 1;
            }
            Paths::ensureDirectory(dirname($to));
            if (is_dir($from)) {
                EngineRuntime::copyTree($from, $to);
            } else {
                copy($from, $to);
            }
        }
        EngineRuntime::info("Copied {$source} -> {$destination}");
        return 0;
    }

    /**
     * @param list<string>|null $services
     */
    public function cmdRm(?array $services = null, bool $stop = false, bool $force = false, bool $volumes = false): int
    {
        $names = $services !== null && $services !== [] ? $this->filterServices($services) : $this->config->getServiceNames();
        foreach ($names as $name) {
            $pid = $this->state->getPid($name);
            if ($pid !== null && !$stop && !$force) {
                EngineRuntime::warn("Service '{$name}' is running; use --stop or --force to remove");
                continue;
            }
            if ($pid !== null) {
                $this->services->stop($name);
            }
            $container = (string) $this->config->services[$name]['container_name'];
            EngineRuntime::info("Removing container: {$container}");
            EngineRuntime::udocker($force ? ['rm', '-f', $container] : ['rm', $container], false);
            $this->volumes->cleanupTmpfs($name);
            $this->state->cleanupAnonymousVolumes($name);
            $this->state->removeServiceState($name);
        }
        if ($volumes) {
            foreach (array_keys($this->config->volumes) as $volumeName) {
                $path = $this->state->getVolumePath((string) $volumeName);
                if (is_dir($path)) {
                    EngineRuntime::removeRecursive($path);
                }
            }
        }
        return 0;
    }

    /**
     * @param list<string>|null $services
     */
    public function cmdCreate(?array $services = null): int
    {
        $this->state->init();
        $this->network->generateHostsFile();
        $this->volumes->ensureVolumes();
        foreach ($this->filterServices($services) as $name) {
            $service = $this->config->services[$name];
            if (!empty($service['build']) && empty($service['image'])) {
                EngineRuntime::warn("Service '{$name}' uses build directive without image — skipping");
                continue;
            }
            if (!$this->services->create($name, false)) {
                EngineRuntime::error("Could not create the container for service '{$name}'");
                continue;
            }
            $this->network->injectHostsToContainer((string) $service['container_name']);
            $this->state->setServiceState($name, ['status' => 'created']);
            EngineRuntime::info("Created container: {$service['container_name']}");
        }
        return 0;
    }

    /**
     * @param list<string>|null $services
     */
    public function cmdPause(?array $services = null): int
    {
        foreach ($this->serviceNamesOrAll($services) as $name) {
            $pid = $this->state->getPid($name);
            if ($pid === null) {
                EngineRuntime::warn("Service '{$name}' is not running");
                continue;
            }
            EngineRuntime::info("Pausing service: {$name}");
            EngineRuntime::kill($pid, EngineRuntime::signalNumber('SIGSTOP'), true);
            $this->state->setServiceState($name, ['status' => 'paused']);
        }
        return 0;
    }

    /**
     * @param list<string>|null $services
     */
    public function cmdUnpause(?array $services = null): int
    {
        foreach ($this->serviceNamesOrAll($services) as $name) {
            $pid = $this->state->getPid($name);
            if ($pid === null) {
                EngineRuntime::warn("Service '{$name}' is not running");
                continue;
            }
            EngineRuntime::info("Unpausing service: {$name}");
            EngineRuntime::kill($pid, EngineRuntime::signalNumber('SIGCONT'), true);
            $this->state->setServiceState($name, ['status' => 'running']);
        }
        return 0;
    }

    /**
     * @param list<string>|null $services
     */
    public function cmdEvents(?array $services = null): int
    {
        $this->state->init();
        $names = $this->serviceNamesOrAll($services);
        $lastStates = [];
        printf("%-25s %-20s %s\n", 'TIMESTAMP', 'SERVICE', 'EVENT');
        while (true) {
            foreach ($names as $name) {
                $state = $this->state->getServiceState($name);
                $status = $state['status'] ?? 'not created';
                if ($this->state->getPid($name) !== null) {
                    $status = 'running';
                }
                if (($lastStates[$name] ?? null) !== $status) {
                    printf("%-25s %-20s %s\n", date('Y-m-d H:i:s'), $name, $status);
                    $lastStates[$name] = $status;
                }
            }
            sleep(2);
        }
    }

    public function cmdConfig(bool $servicesOnly = false, bool $volumesOnly = false): int
    {
        if ($servicesOnly) {
            foreach ($this->config->getStartupOrder() as $name) {
                echo $name . "\n";
            }
            return 0;
        }
        if ($volumesOnly) {
            foreach (array_keys($this->config->volumes) as $name) {
                echo $name . "\n";
            }
            return 0;
        }

        echo "Project: {$this->config->projectName}\n";
        echo 'Compose file(s): ' . implode(', ', $this->config->filepaths) . "\n";
        echo 'Exec mode: ' . EngineRuntime::execMode() . "\n\n";
        echo 'Startup order: ' . implode(' -> ', $this->config->getStartupOrder()) . "\n\n";
        echo "Services:\n";
        foreach ($this->config->getStartupOrder() as $name) {
            $service = $this->config->services[$name];
            echo "  {$name}:\n";
            echo "    image: {$service['image']}\n";
            echo "    container: {$service['container_name']}\n";
            if (!empty($service['build'])) {
                echo "    build: {$service['build']} (not supported by udocker)\n";
            }
            if (!empty($service['ports'])) {
                $ports = [];
                foreach ($service['ports'] as $port) {
                    $ports[] = "{$port['host']}:{$port['container']}";
                }
                echo '    ports: ' . implode(', ', $ports) . "\n";
            }
            if (!empty($service['depends_on'])) {
                $deps = [];
                foreach ($service['depends_on'] as $dep) {
                    $deps[] = "{$dep['name']} ({$dep['condition']})";
                }
                echo '    depends_on: ' . implode(', ', $deps) . "\n";
            }
            if (!empty($service['environment'])) {
                echo '    env: ' . count($service['environment']) . " vars\n";
            }
            echo "    restart: {$service['restart']}\n\n";
        }
        echo "Networks:\n";
        if ($this->config->networks !== []) {
            foreach (array_keys($this->config->networks) as $network) {
                echo "  {$network} -> host network (/etc/hosts name mapping)\n";
            }
        } else {
            echo "  default -> host network (/etc/hosts name mapping)\n";
        }
        echo "\n";
        if ($this->config->volumes !== []) {
            echo "Named volumes:\n";
            foreach (array_keys($this->config->volumes) as $volume) {
                echo "  {$volume} -> {$this->state->getVolumePath((string) $volume)}\n";
            }
            echo "\n";
        }
        return 0;
    }

    public function requestShutdown(): void
    {
        $this->shutdownRequested = true;
    }

    /**
     * @param list<string>|null $services
     * @return list<string>
     */
    private function filterServices(?array $services): array
    {
        if ($services === null || $services === []) {
            return $this->config->getStartupOrder();
        }
        foreach ($services as $name) {
            if (!isset($this->config->services[$name])) {
                EngineRuntime::error("Unknown service: '{$name}'");
                EngineRuntime::info('Available services: ' . implode(', ', $this->config->getServiceNames()));
                throw new \InvalidArgumentException("Unknown service: '{$name}'");
            }
        }
        return array_values($services);
    }

    /**
     * @param array<string, true> $needed
     */
    private function collectDependencies(string $name, array &$needed): void
    {
        if (isset($needed[$name])) {
            return;
        }
        $needed[$name] = true;
        foreach ($this->config->getDependsOnNames($name) as $dep) {
            $this->collectDependencies($dep, $needed);
        }
    }

    private function removeOrphans(): void
    {
        $known = array_fill_keys($this->config->getServiceNames(), true);
        foreach (array_keys($this->state->getAllStates()) as $name) {
            if (!isset($known[$name])) {
                EngineRuntime::info("Removing orphan service: {$name}");
                $this->services->remove((string) $name);
            }
        }
    }

    private function waitForDependencyConditions(string $serviceName): void
    {
        foreach ($this->config->getDependsOn($serviceName) as $dep) {
            $depName = $dep['name'];
            $condition = $dep['condition'] ?? 'service_started';
            if ($condition === 'service_started') {
                continue;
            }
            if ($condition === 'service_healthy') {
                EngineRuntime::info("Waiting for {$depName} to be healthy before starting {$serviceName}");
                if (!$this->services->checkHealth($depName)) {
                    throw new HealthCheckError(
                        "service '{$depName}' did not become healthy; not starting '{$serviceName}'"
                    );
                }
            } elseif ($condition === 'service_completed_successfully') {
                EngineRuntime::info("Waiting for {$depName} to complete before starting {$serviceName}");
                $this->waitForSuccessfulCompletion($depName, $serviceName);
            } else {
                EngineRuntime::warn("depends_on condition '{$condition}' for '{$depName}' is not supported");
            }
        }
    }

    private function waitForSuccessfulCompletion(string $dependency, string $serviceName): void
    {
        $lastNotice = microtime(true);
        while ($this->state->getPid($dependency) !== null) {
            if (microtime(true) - $lastNotice >= 5) {
                EngineRuntime::info("Still waiting for {$dependency} to complete");
                $lastNotice = microtime(true);
            }
            usleep(100_000);
        }

        $state = $this->state->getServiceState($dependency);
        if (!array_key_exists('last_exit_code', $state)) {
            throw new DependencyConditionError(
                "could not determine the exit status of '{$dependency}'; not starting '{$serviceName}'"
            );
        }
        if ((int) $state['last_exit_code'] !== 0) {
            throw new DependencyConditionError(
                "service '{$dependency}' exited with code {$state['last_exit_code']}; not starting '{$serviceName}'"
            );
        }
        EngineRuntime::info("Service '{$dependency}' completed successfully");
    }

    /**
     * @param list<string> $services
     * @return list<string>
     */
    private function exitedServices(array $services): array
    {
        $exited = [];
        foreach ($services as $name) {
            if ($this->state->getPid($name) === null) {
                $state = $this->state->getServiceState($name);
                if (($state['status'] ?? null) === 'running') {
                    $exited[] = $name;
                }
            }
        }
        return $exited;
    }

    /**
     * @param list<string> $names
     */
    private function printStatusTable(array $names): void
    {
        $header = sprintf("%-20s %-30s %-25s %s", 'SERVICE', 'CONTAINER', 'STATUS', 'PORTS');
        echo $header . "\n";
        echo str_repeat('-', strlen($header) + 20) . "\n";
        foreach ($names as $name) {
            $service = $this->config->services[$name];
            $ports = [];
            foreach ($service['ports'] ?? [] as $port) {
                $ports[] = "{$port['host']}->{$port['container']}/{$port['protocol']}";
            }
            printf(
                "%-20s %-30s %-25s %s\n",
                $name,
                $service['container_name'],
                $this->services->getStatus($name),
                implode(', ', $ports)
            );
        }
    }

    /**
     * @param list<string>|null $services
     * @return list<string>
     */
    private function serviceNamesOrAll(?array $services): array
    {
        return $services !== null && $services !== []
            ? $this->filterServices($services)
            : $this->config->getServiceNames();
    }

    /**
     * @return list<string>
     */
    private function logHistoryPaths(string $serviceName): array
    {
        $current = $this->state->getLogPath($serviceName);
        $rotated = [];
        foreach (glob($current . '.*') ?: [] as $candidate) {
            $suffix = substr($candidate, strlen($current) + 1);
            if (ctype_digit($suffix)) {
                $rotated[] = [(int) $suffix, $candidate];
            }
        }
        usort($rotated, static fn (array $left, array $right): int => $right[0] <=> $left[0]);
        $paths = array_map(static fn (array $item): string => $item[1], $rotated);
        $paths[] = $current;
        return $paths;
    }

    /**
     * @return list<string>
     */
    private function readLogHistory(string $serviceName, ?int $tail): array
    {
        $lines = [];
        foreach ($this->logHistoryPaths($serviceName) as $path) {
            $text = @file_get_contents($path);
            if ($text === false) {
                continue;
            }
            $text = rtrim($text, "\r\n");
            if ($text === '') {
                continue;
            }
            foreach (preg_split('/\R/', $text) ?: [] as $line) {
                $lines[] = $line;
            }
        }
        if ($tail !== null && $tail > 0) {
            return array_slice($lines, -$tail);
        }
        return $lines;
    }

    /**
     * @return array{0: ?string, 1: string}
     */
    private function splitContainerPath(string $spec): array
    {
        $position = strpos($spec, ':');
        if ($position === false) {
            return [null, $spec];
        }
        return [substr($spec, 0, $position), substr($spec, $position + 1)];
    }
}
