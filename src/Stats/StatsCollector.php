<?php

declare(strict_types=1);

namespace DockerHandler\Stats;

use DockerHandler\Backend\ComposeBackend;
use DockerHandler\Backend\ComposeCommand;
use DockerHandler\Project\Project;
use DockerHandler\Project\ProjectResolver;
use DockerHandler\Util\Executable;
use DockerHandler\Util\Process;

final class StatsCollector
{
    /**
     * @param list<string> $services
     * @param null|callable(string): ?string $which
     * @param null|callable(list<string>, string): ?string $run
     */
    public static function collectContainers(
        Project $project,
        ComposeBackend $backend,
        array $services = [],
        mixed $which = null,
        mixed $run = null
    ): ContainersReport {
        $merged = ProjectResolver::expandIncludes($project);
        $document = ProjectResolver::loadComposeDocument($merged);
        $declared = $document['services'] ?? null;
        $names = is_array($declared) ? array_keys($declared) : [];

        if ($services !== []) {
            $wanted = array_flip($services);
            $names = array_values(array_filter($names, static fn (int|string $name): bool => isset($wanted[(string) $name])));
        }

        $projectKey = $project->projectName
            ?? ProjectResolver::normalizeProjectName(basename($project->directory));
        $names = array_map(static fn (int|string $name): string => (string) $name, $names);

        if ($services !== [] && $names === []) {
            return new ContainersReport($projectKey, []);
        }

        $which ??= static fn (string $program): ?string => Executable::which($program);
        $run ??= static fn (array $argv, string $directory): ?string => self::defaultRun($argv, $directory);

        if (in_array($backend->kind, ['docker', 'docker-compose'], true) && $which('docker') !== null) {
            $rows = self::dockerContainers($merged, $backend, $names, $run);
        } else {
            $rows = array_map(static fn (string $name): ContainerInfo => new ContainerInfo($name), $names);
        }

        return new ContainersReport($projectKey, $rows);
    }

    /**
     * @param null|callable(string): ?string $which
     * @param null|callable(list<string>, string): ?string $run
     */
    public static function collectContainerStats(
        string $container,
        ComposeBackend $backend,
        mixed $which = null,
        mixed $run = null
    ): ContainerStats {
        $which ??= static fn (string $program): ?string => Executable::which($program);
        $run ??= static fn (array $argv, string $directory): ?string => self::defaultRun($argv, $directory);

        if (in_array($backend->kind, ['docker', 'docker-compose'], true) && $which('docker') !== null) {
            $output = $run([
                'docker',
                'stats',
                '--no-stream',
                '--format',
                '{{json .}}',
                $container,
            ], \DockerHandler\Util\Paths::cwd());
            $values = self::firstStat($output);
            if ($values !== []) {
                return new ContainerStats(
                    container: $container,
                    cpu: self::value($values['CPUPerc'] ?? null),
                    memory: self::value($values['MemUsage'] ?? null),
                    memoryPercent: self::value($values['MemPerc'] ?? null),
                );
            }
        }

        return new ContainerStats($container);
    }

    /**
     * Collect stats for several containers in one Docker call.
     *
     * @param list<string> $containers
     * @param null|callable(string): ?string $which
     * @param null|callable(list<string>, string): ?string $run
     * @return array<string, ContainerStats>
     */
    public static function collectContainerStatsBulk(
        array $containers,
        ComposeBackend $backend,
        mixed $which = null,
        mixed $run = null
    ): array {
        $which ??= static fn (string $program): ?string => Executable::which($program);
        $run ??= static fn (array $argv, string $directory): ?string => self::defaultRun($argv, $directory);

        $stats = [];
        foreach ($containers as $container) {
            $stats[$container] = new ContainerStats($container);
        }
        if ($containers === []
            || !in_array($backend->kind, ['docker', 'docker-compose'], true)
            || $which('docker') === null) {
            return $stats;
        }

        $output = $run([
            'docker',
            'stats',
            '--no-stream',
            '--format',
            '{{json .}}',
            ...$containers,
        ], \DockerHandler\Util\Paths::cwd());

        foreach (preg_split('/\R/', (string) $output) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $values = json_decode($line, true);
            if (!is_array($values)) {
                continue;
            }
            $name = (string) ($values['Name'] ?? $values['Container'] ?? '');
            if ($name === '' || !array_key_exists($name, $stats)) {
                continue;
            }
            $stats[$name] = new ContainerStats(
                container: $name,
                cpu: self::value($values['CPUPerc'] ?? null),
                memory: self::value($values['MemUsage'] ?? null),
                memoryPercent: self::value($values['MemPerc'] ?? null),
            );
        }

        return $stats;
    }

    /**
     * @param null|callable(): ?float $cpuReader
     * @param null|callable(): array{0: ?int, 1: ?int, 2: ?float} $memoryReader
     */
    public static function collectMachineUsage(
        mixed $cpuReader = null,
        mixed $memoryReader = null
    ): MachineUsage {
        $cpuReader ??= static fn (): ?float => self::readCpuPercent();
        $memoryReader ??= static fn (): array => self::readMemory();
        [$used, $total, $percent] = $memoryReader();
        return new MachineUsage(
            cpuPercent: $cpuReader(),
            memoryUsedBytes: $used,
            memoryTotalBytes: $total,
            memoryUsedPercent: $percent,
        );
    }

    /**
     * @param list<string> $names
     * @param callable(list<string>, string): ?string $run
     * @return list<ContainerInfo>
     */
    private static function dockerContainers(
        Project $project,
        ComposeBackend $backend,
        array $names,
        callable $run
    ): array {
        $psOutput = $run([
            ...$backend->command,
            ...ComposeCommand::composeGlobalArgs($project),
            'ps',
            '-q',
            ...$names,
        ], $project->directory);

        $ids = [];
        foreach (preg_split('/\R/', $psOutput ?? '') ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $ids[] = $line;
            }
        }
        if ($ids === []) {
            return array_map(static fn (string $name): ContainerInfo => new ContainerInfo($name), $names);
        }

        $containers = self::parseInspect($run(['docker', 'inspect', ...$ids], $project->directory));

        $byService = [];
        foreach ($containers as $container) {
            $service = $container['service'];
            if (is_string($service) && $service !== '') {
                $byService[$service][] = $container;
            }
        }

        $rows = [];
        foreach ($names as $name) {
            $found = $byService[$name] ?? [];
            unset($byService[$name]);
            if ($found === []) {
                $rows[] = new ContainerInfo($name);
                continue;
            }
            foreach ($found as $container) {
                $rows[] = new ContainerInfo(
                    service: $name,
                    container: $container['name'],
                    id: $container['id'],
                    state: $container['state'],
                );
            }
        }
        return $rows;
    }

    /**
     * @param list<string> $argv
     */
    private static function defaultRun(array $argv, string $directory): ?string
    {
        try {
            $result = Process::run($argv, $directory, null, true, 10.0);
        } catch (\Throwable) {
            return null;
        }
        return $result->exitCode === 0 ? $result->stdout : null;
    }

    /**
     * @return list<array{id: string, name: string, service: ?string, state: ?string}>
     */
    private static function parseInspect(?string $output): array
    {
        if ($output === null || $output === '') {
            return [];
        }
        try {
            $data = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        if (!is_array($data) || !array_is_list($data)) {
            return [];
        }

        $containers = [];
        foreach ($data as $item) {
            if (!is_array($item)) {
                continue;
            }
            $containerId = $item['Id'] ?? null;
            if (!is_string($containerId)) {
                continue;
            }
            $name = $item['Name'] ?? null;
            if (!is_string($name)) {
                $name = substr($containerId, 0, 12);
            }
            $name = ltrim($name, '/');
            $config = $item['Config'] ?? null;
            $labels = is_array($config) ? ($config['Labels'] ?? null) : null;
            $service = is_array($labels) ? ($labels['com.docker.compose.service'] ?? null) : null;
            $state = $item['State'] ?? null;
            $status = is_array($state) ? ($state['Status'] ?? null) : null;

            $containers[] = [
                'id' => $containerId,
                'name' => $name,
                'service' => is_string($service) ? $service : null,
                'state' => is_string($status) ? $status : null,
            ];
        }
        return $containers;
    }

    /**
     * @return array<string, mixed>
     */
    private static function firstStat(?string $output): array
    {
        if ($output === null || $output === '') {
            return [];
        }
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            try {
                $item = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                continue;
            }
            if (is_array($item)) {
                return $item;
            }
        }
        return [];
    }

    private static function value(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $text = trim($value);
        if ($text === '' || $text === '--') {
            return null;
        }
        return $text;
    }

    public static function readCpuPercent(): ?float
    {
        $first = self::readCpuTimes();
        if ($first === null) {
            return null;
        }
        usleep(100_000);
        $second = self::readCpuTimes();
        if ($second === null) {
            return null;
        }
        return self::cpuPercent($first, $second);
    }

    /**
     * @param array{0: int, 1: int} $first
     * @param array{0: int, 1: int} $second
     */
    public static function cpuPercent(array $first, array $second): ?float
    {
        $idleDelta = $second[0] - $first[0];
        $totalDelta = $second[1] - $first[1];
        if ($totalDelta <= 0) {
            return null;
        }
        $busy = max(min($totalDelta - $idleDelta, $totalDelta), 0);
        return round(100.0 * $busy / $totalDelta, 1);
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private static function readCpuTimes(): ?array
    {
        $handle = @fopen('/proc/stat', 'r');
        if ($handle === false) {
            return null;
        }
        $line = fgets($handle);
        fclose($handle);
        if ($line === false) {
            return null;
        }
        $parts = preg_split('/\s+/', trim($line)) ?: [];
        if ($parts === [] || $parts[0] !== 'cpu') {
            return null;
        }
        $values = [];
        foreach (array_slice($parts, 1) as $part) {
            if (preg_match('/^-?\d+$/', $part) !== 1) {
                return null;
            }
            $values[] = (int) $part;
        }
        if (count($values) < 4) {
            return null;
        }
        $idle = $values[3] + (count($values) > 4 ? $values[4] : 0);
        $total = count($values) >= 8
            ? array_sum(array_slice($values, 0, 8))
            : array_sum($values);
        return [$idle, $total];
    }

    /**
     * @return array{0: ?int, 1: ?int, 2: ?float}
     */
    private static function readMemory(): array
    {
        $lines = @file('/proc/meminfo');
        if ($lines === false) {
            return [null, null, null];
        }
        $info = self::parseMeminfo($lines);
        $total = $info['MemTotal'] ?? null;
        if ($total === null || $total <= 0) {
            return [null, null, null];
        }
        $available = $info['MemAvailable'] ?? null;
        if ($available === null) {
            $available = ($info['MemFree'] ?? 0) + ($info['Buffers'] ?? 0) + ($info['Cached'] ?? 0);
        }
        $used = max($total - $available, 0);
        return [$used, $total, round(100.0 * $used / $total, 1)];
    }

    /**
     * @param list<string> $lines
     * @return array<string, int>
     */
    public static function parseMeminfo(array $lines): array
    {
        $info = [];
        foreach ($lines as $line) {
            $position = strpos($line, ':');
            if ($position === false) {
                continue;
            }
            $key = trim(substr($line, 0, $position));
            $rest = substr($line, $position + 1);
            $parts = preg_split('/\s+/', trim($rest)) ?: [];
            if ($parts === [] || preg_match('/^-?\d+$/', $parts[0]) !== 1) {
                continue;
            }
            $info[$key] = (int) $parts[0] * 1024;
        }
        return $info;
    }
}
