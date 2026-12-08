<?php

declare(strict_types=1);

namespace DockerHandler\Engine;

use DockerHandler\Log\PythonLogPump;
use DockerHandler\Util\Executable;
use DockerHandler\Util\Paths;
use DockerHandler\Util\Process;
use DockerHandler\Util\ProcessResult;
use DockerHandler\Util\Shell;

final class ServiceManager
{
    /** @var array<string, string> */
    private const ULIMIT_RESOURCES = [
        'core' => 'RLIMIT_CORE',
        'cpu' => 'RLIMIT_CPU',
        'data' => 'RLIMIT_DATA',
        'fsize' => 'RLIMIT_FSIZE',
        'locks' => 'RLIMIT_LOCKS',
        'memlock' => 'RLIMIT_MEMLOCK',
        'msgqueue' => 'RLIMIT_MSGQUEUE',
        'nice' => 'RLIMIT_NICE',
        'nofile' => 'RLIMIT_NOFILE',
        'nproc' => 'RLIMIT_NPROC',
        'rss' => 'RLIMIT_RSS',
        'rtprio' => 'RLIMIT_RTPRIO',
        'rttime' => 'RLIMIT_RTTIME',
        'sigpending' => 'RLIMIT_SIGPENDING',
        'stack' => 'RLIMIT_STACK',
    ];

    /** @var array<string, resource> */
    private array $processes = [];

    /**
     * @param null|callable(list<string>, bool, bool): ProcessResult $udocker
     */
    public function __construct(
        public readonly mixed $config,
        public readonly mixed $state = null,
        public readonly mixed $network = null,
        public readonly mixed $volumes = null,
        private readonly mixed $udocker = null,
        public readonly string $udockerBinary = 'udocker',
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function service(string $name): array
    {
        $services = $this->config->services ?? [];
        if (!isset($services[$name]) || !is_array($services[$name])) {
            throw new \InvalidArgumentException("Unknown service: '{$name}'");
        }
        return $services[$name];
    }

    public function pull(string $serviceName, bool $ignoreFailures = false): bool
    {
        $service = $this->service($serviceName);
        $image = $service['image'] ?? null;
        if (!empty($service['build']) && empty($service['image'])) {
            EngineRuntime::warn(
                "Service '{$serviceName}' uses build, which udocker does not support. Please build elsewhere then save/load"
            );
            return false;
        }
        if (!is_string($image) || $image === '') {
            return false;
        }

        EngineRuntime::info("Pulling image: {$image}");
        $result = $this->udocker(['pull', $image], false);
        if ($result->exitCode !== 0) {
            if ($ignoreFailures) {
                EngineRuntime::warn("Failed to pull {$image}, ignoring");
                return true;
            }
            EngineRuntime::error("Failed to pull {$image}");
            return false;
        }
        return true;
    }

    public function imagePresent(?string $image): bool
    {
        if ($image === null || $image === '') {
            return false;
        }
        return $this->udocker(['inspect', $image], false, true)->exitCode === 0;
    }

    public function ensureImage(string $serviceName): bool
    {
        $service = $this->service($serviceName);
        $image = $service['image'] ?? null;
        if (!is_string($image) || $image === '') {
            EngineRuntime::error("Service '{$serviceName}' has no image");
            return false;
        }
        if ($this->imagePresent($image)) {
            EngineRuntime::debug("Image already available: {$image}");
            return true;
        }
        if (!empty($service['build'])) {
            EngineRuntime::warn(
                "Image '{$image}' for service '{$serviceName}' is not available locally, and udocker cannot build it"
            );
            return false;
        }
        return $this->pull($serviceName);
    }

    public function create(string $serviceName, bool $force = false): bool
    {
        $service = $this->service($serviceName);
        $containerName = (string) $service['container_name'];
        $image = $service['image'] ?? null;
        if (!is_string($image) || $image === '') {
            return false;
        }

        $inspect = $this->udocker(['inspect', $containerName], false, true);
        if ($inspect->exitCode === 0 && !$force) {
            EngineRuntime::info("Container '{$containerName}' already exists, skipping creation");
            return true;
        }
        if ($inspect->exitCode === 0 && $force) {
            EngineRuntime::info("Removing old container '{$containerName}'");
            $this->udocker(['rm', '-f', $containerName], false);
        }

        if (!$this->ensureImage($serviceName)) {
            return false;
        }

        EngineRuntime::info("Creating container: {$containerName} <- {$image}");
        $create = $this->udocker(['create', "--name={$containerName}", $image], false);
        if ($create->exitCode !== 0) {
            EngineRuntime::error("Failed to create container '{$containerName}'");
            return false;
        }

        $this->udocker(['setup', '--execmode=' . EngineRuntime::execMode(), $containerName], false);
        $this->network?->injectHostsToContainer($containerName);
        $this->state?->setServiceState($serviceName, [
            'container_name' => $containerName,
            'image' => $image,
            'created' => true,
        ]);
        return true;
    }

    /**
     * @return list<string>
     */
    private function splitShellLike(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (is_array($value)) {
            return array_map(static fn (mixed $item): string => (string) $item, array_values($value));
        }
        try {
            return Shell::split((string) $value);
        } catch (\InvalidArgumentException) {
            return preg_split('/\s+/', trim((string) $value)) ?: [];
        }
    }

    /**
     * @return array{0: mixed, 1: list<string>, 2: list<string>}
     */
    private function entrypointAndCommand(string $serviceName): array
    {
        $service = $this->service($serviceName);
        $rawEntrypoint = $service['entrypoint'] ?? null;
        $entrypoint = $this->splitShellLike($rawEntrypoint);
        $command = $this->splitShellLike($service['command'] ?? null);
        return [$rawEntrypoint, $entrypoint, $command];
    }

    /**
     * @return list<string>
     */
    public function serviceCommand(string $serviceName): array
    {
        [, $entrypoint, $command] = $this->entrypointAndCommand($serviceName);
        if ($entrypoint !== []) {
            return [...array_slice($entrypoint, 1), ...$command];
        }
        return $command;
    }

    private function resolveSecretOrConfig(string $name, string $kind): ?string
    {
        $definitions = $kind === 'secret' ? ($this->config->secrets ?? []) : ($this->config->configs ?? []);
        $definition = is_array($definitions[$name] ?? null) ? $definitions[$name] : [];
        if (isset($definition['file']) && is_string($definition['file'])) {
            $source = Paths::expandUser($definition['file']);
            if (!Paths::isAbsolute($source)) {
                $source = $this->config->projectDir . '/' . $source;
            }
            return file_exists($source) ? Paths::resolve($source) : null;
        }
        $fallback = $this->config->projectDir . '/' . ($kind === 'secret' ? 'secrets' : 'configs') . '/' . $name;
        return file_exists($fallback) ? Paths::resolve($fallback) : null;
    }

    /**
     * @return list<string>
     */
    private function secretsAndConfigsArgs(string $serviceName): array
    {
        $service = $this->service($serviceName);
        $args = [];
        foreach ($service['secrets'] ?? [] as $item) {
            $name = (string) ($item['name'] ?? '');
            $source = $this->resolveSecretOrConfig($name, 'secret');
            $target = $item['target'] ?? "/run/secrets/{$name}";
            if ($source !== null) {
                $args[] = '--volume';
                $args[] = "{$source}:{$target}";
            } else {
                $definition = $this->config->secrets[$name] ?? [];
                if (is_array($definition) && isset($definition['environment'])) {
                    $envName = (string) $definition['environment'];
                    $value = (string) (getenv($envName) ?: '');
                    $args[] = '-e';
                    $args[] = "{$envName}={$value}";
                }
            }
        }
        foreach ($service['configs'] ?? [] as $item) {
            $name = (string) ($item['name'] ?? '');
            $source = $this->resolveSecretOrConfig($name, 'config');
            $target = $item['target'] ?? "/{$name}";
            if ($source !== null) {
                $args[] = '--volume';
                $args[] = "{$source}:{$target}";
            }
        }
        return $args;
    }

    /**
     * @param list<string> $extraArgs
     * @return list<string>
     */
    public function buildRunArgs(string $serviceName, array $extraArgs = []): array
    {
        $service = $this->service($serviceName);
        $args = [];

        foreach (['shm_size', 'privileged', 'cap_add', 'cap_drop', 'labels', 'init', 'network_mode', 'platform', 'read_only', 'runtime', 'group_add'] as $option) {
            if (!empty($service[$option])) {
                EngineRuntime::warn("Service '{$serviceName}' option '{$option}' is not supported by udocker, ignoring");
            }
        }

        foreach ($service['environment'] ?? [] as $key => $value) {
            if ($value === null) {
                continue;
            }
            $args[] = '-e';
            $args[] = "{$key}={$value}";
        }

        if ($this->volumes !== null) {
            $args = [...$args, ...$this->volumes->getRunArgs($serviceName)];
            $args = [...$args, ...$this->volumes->getTmpfsArgs($serviceName)];
        }

        if ($this->network !== null) {
            $args = [...$args, ...$this->network->getRunArgs()];
            $args = [...$args, ...$this->network->getResolvArgs($serviceName)];
        }

        if (str_starts_with(EngineRuntime::execMode(), 'P')) {
            foreach ($service['ports'] ?? [] as $port) {
                $args[] = '--publish';
                $args[] = "{$port['host']}:{$port['container']}";
            }
        }

        if (!empty($service['working_dir'])) {
            $args[] = '-w';
            $args[] = (string) $service['working_dir'];
        }
        if (!empty($service['user'])) {
            $args[] = '--user';
            $args[] = (string) $service['user'];
        }
        $args[] = '-e';
        $args[] = 'HOSTNAME=' . $service['hostname'];

        $args = [...$args, ...$this->secretsAndConfigsArgs($serviceName)];

        [$rawEntrypoint, $entrypoint] = $this->entrypointAndCommand($serviceName);
        if ($rawEntrypoint === '') {
            $args[] = '--entrypoint';
            $args[] = '';
        } elseif ($entrypoint !== []) {
            $args[] = '--entrypoint';
            $args[] = $entrypoint[0];
        }

        if (!empty($service['devices']) && str_starts_with(EngineRuntime::execMode(), 'R')) {
            foreach ($service['devices'] as $device) {
                $args[] = '--device';
                $args[] = (string) $device;
            }
        }

        return [...$args, ...$extraArgs];
    }

    private function populateVolumes(string $serviceName): void
    {
        if ($this->volumes === null) {
            return;
        }
        $containerName = (string) $this->service($serviceName)['container_name'];
        $result = $this->udocker(['inspect', '-p', $containerName], false, true);
        $rootfs = trim($result->stdout);
        if ($result->exitCode !== 0 || $rootfs === '') {
            EngineRuntime::debug("Could not inspect the rootfs for {$containerName}; skipping volume copy-up");
            return;
        }
        $this->volumes->populateVolumes($serviceName, $rootfs);
    }

    /**
     * @return list<array{0: int|string, 1: int, 2: int}>
     */
    public function ulimitValues(string $serviceName): array
    {
        $raw = $this->service($serviceName)['ulimits'] ?? null;
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            return [];
        }

        $limits = [];
        foreach ($raw as $name => $spec) {
            $resourceName = self::ULIMIT_RESOURCES[(string) $name] ?? null;
            if ($resourceName === null) {
                EngineRuntime::warn("Service '{$serviceName}' ulimit '{$name}' is not supported");
                continue;
            }
            $resourceId = defined($resourceName) ? constant($resourceName) : $resourceName;

            if (is_array($spec)) {
                $soft = self::limitValue($spec['soft'] ?? null);
                $hard = self::limitValue($spec['hard'] ?? null);
                if ($soft === null) {
                    $soft = $hard;
                }
                if ($hard === null) {
                    $hard = $soft;
                }
            } else {
                $soft = $hard = self::limitValue($spec);
            }

            if ($soft === null && $hard === null) {
                continue;
            }
            $limits[] = [$resourceId, (int) $soft, (int) $hard];
        }
        return $limits;
    }

    /**
     * Apply compose ulimits to the udocker child and everything it spawns.
     *
     * udocker has no --ulimit flag, so the limits are set on the launcher
     * process with prlimit. The container process inherits them.
     *
     * @param list<string> $command
     * @return list<string>
     */
    private function applyUlimitWrapper(string $serviceName, array $command): array
    {
        $limits = $this->ulimitValues($serviceName);
        if ($limits === []) {
            return $command;
        }
        $prlimit = Executable::which('prlimit');
        if ($prlimit === null) {
            EngineRuntime::warn(
                "Service '{$serviceName}' ulimits cannot be applied because prlimit is not installed"
            );
            return $command;
        }

        $options = [];
        foreach ($limits as [$resourceId, $soft, $hard]) {
            $resource = null;
            foreach (self::ULIMIT_RESOURCES as $name => $constant) {
                if ($constant === $resourceId
                    || (defined($constant) && constant($constant) === $resourceId)) {
                    $resource = $name;
                    break;
                }
            }
            if ($resource === null) {
                continue;
            }
            $softValue = $soft < 0 ? 'unlimited' : (string) $soft;
            $hardValue = $hard < 0 ? 'unlimited' : (string) $hard;
            $options[] = escapeshellarg("--{$resource}={$softValue}:{$hardValue}");
        }

        $script = escapeshellarg($prlimit)
            . ' --pid $$ '
            . implode(' ', $options)
            . ' >/dev/null 2>&1; exec "$@"';
        return ['sh', '-c', $script, 'udocker-compose-ulimit', ...$command];
    }

    public static function limitValue(mixed $value): ?int
    {
        if ($value === null || is_bool($value)) {
            return null;
        }
        if (is_string($value)) {
            $text = strtolower(trim($value));
            if (in_array($text, ['unlimited', 'infinity', '-1'], true)) {
                return -1;
            }
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[+-]?\d+$/', trim($value)) === 1) {
            return (int) $value;
        }
        return null;
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    public function rotationSettings(string $serviceName): ?array
    {
        $logging = $this->service($serviceName)['logging'] ?? null;
        if (!is_array($logging)) {
            return null;
        }

        $driver = $logging['driver'] ?? null;
        if ($driver && !in_array($driver, ['json-file', 'local'], true)) {
            EngineRuntime::warn(
                "Service '{$serviceName}' logging driver '{$driver}' is not supported by udocker; text logs are written without rotation"
            );
            return null;
        }

        $options = $logging['options'] ?? [];
        if (!is_array($options) || ($options !== [] && array_is_list($options))) {
            EngineRuntime::warn(
                "Service '{$serviceName}' logging options must be a mapping; log rotation disabled"
            );
            return null;
        }

        $maxSize = $options['max-size'] ?? null;
        $maxFile = $options['max-file'] ?? null;
        if ($maxSize === null) {
            if ($maxFile !== null) {
                EngineRuntime::warn(
                    "Service '{$serviceName}' logging option max-file requires max-size; log rotation disabled"
                );
            }
            return null;
        }

        try {
            $maxBytes = \DockerHandler\Log\LogPump::parseSize($maxSize);
        } catch (\InvalidArgumentException) {
            EngineRuntime::warn(
                "Service '{$serviceName}' logging max-size " . var_export($maxSize, true) . ' is invalid; log rotation disabled'
            );
            return null;
        }
        if ($maxBytes <= 0) {
            EngineRuntime::warn(
                "Service '{$serviceName}' logging max-size must be positive; log rotation disabled"
            );
            return null;
        }

        if ($maxFile === null) {
            $backupCount = 0;
        } else {
            if (!is_int($maxFile) && !(is_string($maxFile) && preg_match('/^-?\d+$/', trim($maxFile)) === 1)) {
                EngineRuntime::warn(
                    "Service '{$serviceName}' logging max-file " . var_export($maxFile, true) . ' is invalid; log rotation disabled'
                );
                return null;
            }
            $files = (int) $maxFile;
            if ($files < 1) {
                EngineRuntime::warn(
                    "Service '{$serviceName}' logging max-file must be at least 1; log rotation disabled"
                );
                return null;
            }
            $backupCount = $files - 1;
        }

        return [$maxBytes, $backupCount];
    }

    public function start(string $serviceName, bool $detach = true): bool
    {
        $service = $this->service($serviceName);
        $containerName = (string) $service['container_name'];

        $pid = $this->state?->getPid($serviceName);
        if ($pid !== null) {
            EngineRuntime::info("Service '{$serviceName}' is already running (PID: {$pid})");
            return true;
        }

        $this->volumes?->resetTmpfs($serviceName);
        $runArgs = $this->buildRunArgs($serviceName);
        $this->populateVolumes($serviceName);
        $command = [
            EngineRuntime::udockerBinary(),
            'run',
            ...$runArgs,
            $containerName,
            ...$this->serviceCommand($serviceName),
        ];
        $command = $this->applyUlimitWrapper($serviceName, $command);

        EngineRuntime::info("Starting service: {$serviceName} (container: {$containerName})");
        EngineRuntime::debug('Command: ' . Shell::join($command));

        if (!$detach) {
            try {
                $result = Process::run($command, $this->config->projectDir);
                return $result->exitCode === 0;
            } catch (\Throwable $error) {
                EngineRuntime::error($error->getMessage());
                return false;
            }
        }

        $logPath = $this->state->getLogPath($serviceName);
        Paths::ensureDirectory(dirname($logPath));
        $header = "\n" . str_repeat('=', 60) . "\n"
            . "=== {$serviceName} started at " . date('Y-m-d H:i:s') . " ===\n"
            . str_repeat('=', 60) . "\n";
        file_put_contents($logPath, $header, FILE_APPEND);

        $rotation = $this->rotationSettings($serviceName);
        if ($rotation !== null) {
            $pumpCommand = PythonLogPump::command($logPath, $rotation[0], $rotation[1]);
            $pipeline = Shell::join($command) . ' 2>&1 | ' . Shell::join($pumpCommand);
            if (\DockerHandler\Util\Executable::which('setsid') !== null) {
                $pipeline = 'setsid sh -c ' . escapeshellarg($pipeline);
            }
            $process = @proc_open(
                ['sh', '-c', $pipeline],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']],
                $pipes
            );
        } else {
            $spawnCommand = $command;
            if (\DockerHandler\Util\Executable::which('setsid') !== null) {
                $spawnCommand = ['setsid', ...$command];
            }
            $process = @proc_open(
                $spawnCommand,
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logPath, 'a'], 2 => ['file', $logPath, 'a']],
                $pipes,
                $this->config->projectDir
            );
        }

        if (!is_resource($process)) {
            EngineRuntime::error("Could not start service '{$serviceName}'");
            return false;
        }
        $status = proc_get_status($process);
        $childPid = (int) ($status['pid'] ?? 0);
        $this->processes[$serviceName] = $process;
        $this->state?->savePid($serviceName, $childPid);
        $this->state?->setServiceState($serviceName, ['pid' => $childPid, 'status' => 'running']);
        EngineRuntime::info("  -> PID: {$childPid}, log: {$logPath}");
        return true;
    }

    public function stop(string $serviceName, ?float $timeout = null): bool
    {
        $pid = $this->state?->getPid($serviceName);
        if ($pid === null) {
            EngineRuntime::info("Service '{$serviceName}' is not running");
            return true;
        }

        $service = $this->service($serviceName);
        $signal = EngineRuntime::signalNumber($service['stop_signal'] ?? 'SIGTERM');
        $grace = $timeout ?? (float) ($service['stop_grace_period'] ?? 10.0);

        EngineRuntime::info("Stopping service: {$serviceName} (PID: {$pid}, signal: {$service['stop_signal']})");
        EngineRuntime::kill($pid, $signal, true);

        $deadline = microtime(true) + $grace;
        while (microtime(true) < $deadline) {
            if ($this->state?->getPid($serviceName) === null) {
                break;
            }
            usleep(100_000);
        }
        if ($this->state?->getPid($serviceName) !== null) {
            EngineRuntime::warn("Service '{$serviceName}' did not respond to {$service['stop_signal']}, sending SIGKILL");
            EngineRuntime::kill($pid, 9, true);
            $killDeadline = microtime(true) + 1.0;
            while (microtime(true) < $killDeadline && $this->state?->getPid($serviceName) !== null) {
                usleep(50_000);
            }
        }

        $this->state?->clearPid($serviceName);
        unset($this->processes[$serviceName]);
        $this->state?->setServiceState($serviceName, ['pid' => null, 'status' => 'stopped']);
        return true;
    }

    public function remove(string $serviceName): void
    {
        $containerName = (string) $this->service($serviceName)['container_name'];
        $this->stop($serviceName);
        EngineRuntime::info("Removing container: {$containerName}");
        $this->udocker(['rm', '-f', $containerName], false);
        $this->volumes?->cleanupTmpfs($serviceName);
        $this->state?->cleanupAnonymousVolumes($serviceName);
        $this->state?->removeServiceState($serviceName);
    }

    public function isRunning(string $serviceName): bool
    {
        return $this->state?->getPid($serviceName) !== null;
    }

    public function getStatus(string $serviceName): string
    {
        $pid = $this->state?->getPid($serviceName);
        if ($pid !== null) {
            return "running (PID: {$pid})";
        }
        $state = $this->state?->getServiceState($serviceName) ?? [];
        return !empty($state['created']) ? 'stopped' : 'not created';
    }

    public function checkHealth(string $serviceName, float $timeout = 60.0): bool
    {
        $service = $this->service($serviceName);
        $check = $service['healthcheck'] ?? null;
        if (!is_array($check) || !empty($check['disable']) || empty($check['test'])) {
            return true;
        }

        $test = $check['test'];
        $interval = ComposeConfig::parseDuration($check['interval'] ?? '30s');
        $retries = (int) ($check['retries'] ?? 3);
        $startPeriod = ComposeConfig::parseDuration($check['start_period'] ?? '0s');
        $containerName = (string) $service['container_name'];

        if ($startPeriod > 0) {
            usleep((int) ($startPeriod * 1_000_000));
        }

        if (is_array($test)) {
            $head = (string) ($test[0] ?? '');
            if ($head === 'CMD-SHELL') {
                $checkCommand = (string) ($test[1] ?? '');
            } elseif ($head === 'CMD') {
                $checkCommand = implode(' ', array_map('strval', array_slice($test, 1)));
            } else {
                $checkCommand = implode(' ', array_map('strval', $test));
            }
        } else {
            $checkCommand = (string) $test;
        }

        for ($attempt = 1; $attempt <= $retries; $attempt++) {
            EngineRuntime::debug("Health check {$serviceName}: attempt {$attempt}/{$retries}");
            $result = Process::run(
                [EngineRuntime::udockerBinary(), 'run', $containerName, 'sh', '-c', $checkCommand],
                null,
                null,
                true
            );
            if ($result->exitCode === 0) {
                EngineRuntime::info("Health check passed: {$serviceName}");
                return true;
            }
            if ($attempt < $retries) {
                usleep((int) ($interval * 1_000_000));
            }
        }

        EngineRuntime::warn("Health check failed: {$serviceName} (after {$retries} retries)");
        return false;
    }

    /**
     * @param list<string> $args
     */
    private function udocker(array $args, bool $check = true, bool $capture = false): ProcessResult
    {
        if (is_callable($this->udocker)) {
            return ($this->udocker)($args, $check, $capture);
        }
        return EngineRuntime::udocker($args, $capture);
    }
}
