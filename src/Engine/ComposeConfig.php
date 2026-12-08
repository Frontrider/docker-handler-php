<?php

declare(strict_types=1);

namespace DockerHandler\Engine;

use DockerHandler\Compose\ComposeModel;
use DockerHandler\Exception\ComposeModelError;
use DockerHandler\Util\Paths;

/**
 * Parse and normalize a compose document for the udocker-style engine.
 *
 * This is a port of the parsing half of the Python udocker_compose module. It
 * intentionally does not start processes or manage containers.
 */
final class ComposeConfig
{
    /** @var list<string> */
    public array $filepaths;

    public string $filepath;
    public string $projectDir;
    public string $projectName;

    /** @var array<string, true> */
    public array $profiles;

    /** @var array<string, mixed> */
    public array $raw;

    /** @var array<string, string> */
    public array $env;

    /** @var array<string, array<string, mixed>> */
    public array $services = [];

    /** @var array<string, mixed> */
    public array $networks = [];

    /** @var array<string, mixed> */
    public array $volumes = [];

    /** @var array<string, mixed> */
    public array $secrets = [];

    /** @var array<string, mixed> */
    public array $configs = [];

    /**
     * @param string|list<string> $filepaths
     * @param list<string>|null $profiles
     * @param list<string>|null $envOverrides
     */
    public function __construct(
        string|array $filepaths,
        ?string $projectName = null,
        ?array $profiles = null,
        ?array $envOverrides = null,
        ?string $projectDirectory = null,
    ) {
        if (is_string($filepaths)) {
            $filepaths = [$filepaths];
        }
        $this->filepaths = [];
        foreach ($filepaths as $path) {
            if ($path !== '') {
                $this->filepaths[] = Paths::resolve($path);
            }
        }
        if ($this->filepaths === []) {
            throw new \InvalidArgumentException('At least one compose file path is required');
        }
        $this->filepath = $this->filepaths[0];
        $this->projectDir = $projectDirectory !== null
            ? Paths::resolve($projectDirectory)
            : dirname($this->filepath);
        $this->projectName = $projectName ?? basename($this->projectDir);
        $this->projectName = strtolower(preg_replace('/[^A-Za-z0-9_-]/', '', $this->projectName) ?? '');
        $this->profiles = array_fill_keys($profiles ?? [], true);

        try {
            [$this->raw, $this->env] = ComposeModel::loadComposeFiles(
                $this->filepaths,
                $this->projectDir,
                $envOverrides ?? []
            );
        } catch (ComposeModelError $error) {
            throw new \InvalidArgumentException($error->getMessage(), 0, $error);
        }

        $this->secrets = is_array($this->raw['secrets'] ?? null) ? $this->raw['secrets'] : [];
        $this->configs = is_array($this->raw['configs'] ?? null) ? $this->raw['configs'] : [];
        $this->parse();
    }

    private function parse(): void
    {
        $rawServices = $this->raw['services'] ?? [];
        if (!is_array($rawServices) || $rawServices === []) {
            throw new \InvalidArgumentException('No services definition found in compose file');
        }

        $this->networks = is_array($this->raw['networks'] ?? null) ? $this->raw['networks'] : [];
        $this->volumes = is_array($this->raw['volumes'] ?? null) ? $this->raw['volumes'] : [];

        foreach ($rawServices as $name => $serviceDefinition) {
            if (!is_array($serviceDefinition)) {
                continue;
            }
            $serviceProfiles = $this->normalizeList($serviceDefinition['profiles'] ?? null);
            if ($serviceProfiles !== [] && !$this->hasProfile($serviceProfiles)) {
                continue;
            }
            $this->services[(string) $name] = $this->normalizeService((string) $name, $serviceDefinition);
        }

        if ($this->services === []) {
            throw new \InvalidArgumentException('No services definition found in compose file');
        }
    }

    /**
     * @param list<string> $profiles
     */
    private function hasProfile(array $profiles): bool
    {
        foreach ($profiles as $profile) {
            if (isset($this->profiles[$profile])) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $service
     * @return array<string, mixed>
     */
    private function normalizeService(string $name, array $service): array
    {
        $normalized = [
            'name' => $name,
            'container_name' => $service['container_name'] ?? "{$this->projectName}_{$name}",
            'image' => $service['image'] ?? null,
            'build' => $service['build'] ?? null,
            'command' => $this->normalizeCommand($service['command'] ?? null),
            'entrypoint' => $this->normalizeCommand($service['entrypoint'] ?? null),
            'environment' => $this->environmentWithFiles(
                $service['environment'] ?? null,
                $service['env_file'] ?? null
            ),
            'volumes' => $this->normalizeVolumes($service['volumes'] ?? []),
            'ports' => $this->normalizePorts($service['ports'] ?? []),
            'expose' => $this->normalizeList($service['expose'] ?? []),
            'depends_on' => $this->normalizeDepends($service['depends_on'] ?? null),
            'networks' => $this->normalizeList($service['networks'] ?? null)
                ?: (array_keys($this->networks) ?: ['default']),
            'restart' => $service['restart'] ?? 'no',
            'user' => $service['user'] ?? null,
            'working_dir' => $service['working_dir'] ?? null,
            'hostname' => $service['hostname'] ?? $name,
            'labels' => $this->normalizeLabels($service['labels'] ?? null),
            'stop_signal' => $service['stop_signal'] ?? 'SIGTERM',
            'stop_grace_period' => self::parseDuration($service['stop_grace_period'] ?? '10s'),
            'healthcheck' => $service['healthcheck'] ?? null,
            'shm_size' => $service['shm_size'] ?? null,
            'extra_hosts' => $this->normalizeList($service['extra_hosts'] ?? null),
            'dns' => $this->normalizeList($service['dns'] ?? null),
            'dns_search' => $this->normalizeList($service['dns_search'] ?? null),
            'dns_opt' => $this->normalizeList($service['dns_opt'] ?? null),
            'tmpfs' => $this->normalizeTmpfs($service['tmpfs'] ?? null),
            'privileged' => $service['privileged'] ?? false,
            'devices' => $this->normalizeList($service['devices'] ?? null),
            'cap_add' => $this->normalizeList($service['cap_add'] ?? null),
            'cap_drop' => $this->normalizeList($service['cap_drop'] ?? null),
            'group_add' => $this->normalizeList($service['group_add'] ?? null),
            'init' => $service['init'] ?? false,
            'ulimits' => $service['ulimits'] ?? null,
            'logging' => $service['logging'] ?? null,
            'network_mode' => $service['network_mode'] ?? null,
            'external_links' => $this->normalizeList($service['external_links'] ?? null),
            'platform' => $service['platform'] ?? null,
            'stdin_open' => $service['stdin_open'] ?? false,
            'tty' => $service['tty'] ?? false,
            'read_only' => $service['read_only'] ?? false,
            'runtime' => $service['runtime'] ?? null,
            'domainname' => $service['domainname'] ?? null,
            'secrets' => $this->normalizeSecretsOrConfigs($service['secrets'] ?? []),
            'configs' => $this->normalizeSecretsOrConfigs($service['configs'] ?? []),
            'profiles' => $this->normalizeList($service['profiles'] ?? null),
        ];

        if (!$normalized['image'] && !$normalized['build']) {
            throw new \InvalidArgumentException(
                "Service '{$name}' must specify either image or build"
            );
        }
        if ($normalized['build'] && !$normalized['image']) {
            $normalized['image'] = "{$this->projectName}_{$name}:latest";
        }

        return $normalized;
    }

    private function normalizeCommand(mixed $command): mixed
    {
        return $command;
    }

    private function normalizeTmpfs(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (is_string($value)) {
            return [$value];
        }
        if (is_array($value) && array_is_list($value)) {
            $entries = [];
            foreach ($value as $item) {
                if (!is_string($item)) {
                    throw new \InvalidArgumentException("tmpfs entries must be strings such as '/run:size=64m'");
                }
                $entries[] = $item;
            }
            return $entries;
        }
        throw new \InvalidArgumentException('tmpfs must be a string or a list of strings');
    }

    /**
     * @return array<string, ?string>
     */
    private function normalizeEnv(mixed $environment): array
    {
        if ($environment === null) {
            return [];
        }
        if (is_array($environment) && !array_is_list($environment)) {
            $result = [];
            foreach ($environment as $key => $value) {
                $name = (string) $key;
                $result[$name] = $value === null ? ($this->env[$name] ?? null) : (string) $value;
            }
            return $result;
        }
        if (is_array($environment) && array_is_list($environment)) {
            $result = [];
            foreach ($environment as $item) {
                if (!is_string($item)) {
                    continue;
                }
                if (str_contains($item, '=')) {
                    [$key, $value] = explode('=', $item, 2);
                    $result[$key] = $value;
                } else {
                    $result[$item] = $this->env[$item] ?? null;
                }
            }
            return $result;
        }
        return [];
    }

    /**
     * @return array<string, string>
     */
    private function environmentWithFiles(mixed $environment, mixed $envFiles): array
    {
        $merged = $this->readEnvFiles($envFiles);
        foreach ($this->normalizeEnv($environment) as $key => $value) {
            if ($value === null) {
                unset($merged[$key]);
            } else {
                $merged[$key] = $value;
            }
        }
        return $merged;
    }

    /**
     * @return array<string, string>
     */
    private function readEnvFiles(mixed $value): array
    {
        $merged = [];
        foreach ($this->envFileEntries($value) as $entry) {
            $path = $entry['path'];
            if (!file_exists($path)) {
                if ($entry['required']) {
                    throw new \InvalidArgumentException("env_file not found: {$path}");
                }
                continue;
            }
            if (!is_file($path)) {
                throw new \InvalidArgumentException("env_file is not a file: {$path}");
            }
            $text = @file_get_contents($path);
            if ($text === false) {
                throw new \InvalidArgumentException("cannot read env_file {$path}");
            }
            foreach ($this->readEnvValues($text, $entry['format']) as [$key, $item]) {
                if ($item === null) {
                    unset($merged[$key]);
                } else {
                    $merged[$key] = $item;
                }
            }
        }
        return $merged;
    }

    /**
     * @return list<array{path: string, required: bool, format: string}>
     */
    private function envFileEntries(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (is_string($value) || (is_array($value) && !array_is_list($value))) {
            $items = [$value];
        } elseif (is_array($value)) {
            $items = $value;
        } else {
            throw new \InvalidArgumentException('env_file must be a string, mapping or list');
        }

        $entries = [];
        foreach ($items as $item) {
            if (is_string($item)) {
                $pathText = $item;
                $required = true;
                $format = 'docker';
            } elseif (is_array($item)) {
                $pathText = $item['path'] ?? null;
                $required = $item['required'] ?? true;
                $format = $item['format'] ?? 'docker';
                if (!is_string($pathText) || trim($pathText) === '') {
                    throw new \InvalidArgumentException('env_file mapping requires a path');
                }
                if (!is_bool($required)) {
                    throw new \InvalidArgumentException("env_file {$pathText}: required must be a boolean");
                }
                if (!in_array($format, ['docker', 'raw'], true)) {
                    throw new \InvalidArgumentException("env_file {$pathText}: unsupported format '{$format}'");
                }
            } else {
                throw new \InvalidArgumentException('invalid env_file entry: ' . var_export($item, true));
            }

            $path = Paths::expandUser($pathText);
            if (!Paths::isAbsolute($path)) {
                $path = $this->projectDir . '/' . $path;
            }
            $entries[] = [
                'path' => Paths::resolve($path),
                'required' => $required,
                'format' => $format,
            ];
        }
        return $entries;
    }

    /**
     * @return list<array{0: string, 1: ?string}>
     */
    private function readEnvValues(string $text, string $format): array
    {
        $values = [];
        foreach (preg_split('/\R/', $text) ?: [] as $raw) {
            $line = $format === 'docker' ? trim($raw) : $raw;
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            if ($format === 'raw') {
                $position = strpos($line, '=');
                $key = trim($position === false ? $line : substr($line, 0, $position));
                if ($key === '') {
                    continue;
                }
                $values[] = [$key, $position === false ? null : substr($line, $position + 1)];
                continue;
            }
            $parsed = $this->parseEnvLine($line);
            if ($parsed !== null) {
                $values[] = $parsed;
            }
        }
        return $values;
    }

    /**
     * @return array{0: string, 1: ?string}|null
     */
    private function parseEnvLine(string $line): ?array
    {
        $positions = [];
        foreach ([strpos($line, '='), strpos($line, ':')] as $position) {
            if ($position !== false && $position >= 0) {
                $positions[] = $position;
            }
        }
        if ($positions === []) {
            $key = trim($line);
            return $key !== '' ? [$key, null] : null;
        }

        $position = min($positions);
        $key = trim(substr($line, 0, $position));
        if ($key === '') {
            return null;
        }
        $value = trim(substr($line, $position + 1));
        if ($value === '') {
            return [$key, ''];
        }
        if (str_starts_with($value, "'")) {
            return [$key, $this->parseSingleQuoted($value)];
        }
        if (str_starts_with($value, '"')) {
            return [$key, ComposeModel::interpolateString($this->parseDoubleQuoted($value), $this->env)];
        }
        $parts = preg_split('/\s+#/', $value, 2);
        $value = trim($parts[0] ?? $value);
        return [$key, ComposeModel::interpolateString($value, $this->env)];
    }

    private function parseSingleQuoted(string $text): string
    {
        $chars = '';
        $index = 1;
        $length = strlen($text);
        while ($index < $length) {
            $char = $text[$index];
            if ($char === '\\' && $index + 1 < $length) {
                $following = $text[$index + 1];
                if ($following === "'" || $following === '\\') {
                    $chars .= $following;
                } else {
                    $chars .= $char;
                }
                $index++;
                if ($following === "'" || $following === '\\') {
                    $index++;
                }
                continue;
            }
            if ($char === "'") {
                return $chars;
            }
            $chars .= $char;
            $index++;
        }
        throw new \InvalidArgumentException('unterminated single-quoted env value');
    }

    private function parseDoubleQuoted(string $text): string
    {
        $escapes = [
            'n' => "\n",
            'r' => "\r",
            't' => "\t",
            '"' => '"',
            '\\' => '\\',
        ];
        $chars = '';
        $index = 1;
        $length = strlen($text);
        while ($index < $length) {
            $char = $text[$index];
            if ($char === '\\' && $index + 1 < $length) {
                $following = $text[$index + 1];
                $chars .= $escapes[$following] ?? ('\\' . $following);
                $index += 2;
                continue;
            }
            if ($char === '"') {
                return $chars;
            }
            $chars .= $char;
            $index++;
        }
        throw new \InvalidArgumentException('unterminated double-quoted env value');
    }

    /**
     * @return list<mixed>
     */
    private function normalizeList(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (is_string($value) || is_int($value) || is_float($value)) {
            return [$value];
        }
        if (!is_array($value)) {
            return [];
        }
        return array_is_list($value) ? array_values($value) : array_keys($value);
    }

    /**
     * @return array<string, string>
     */
    private function normalizeLabels(mixed $labels): array
    {
        if ($labels === null) {
            return [];
        }
        if (is_array($labels) && !array_is_list($labels)) {
            $result = [];
            foreach ($labels as $key => $value) {
                $result[(string) $key] = (string) $value;
            }
            return $result;
        }
        $result = [];
        foreach ((array) $labels as $item) {
            if (!is_string($item)) {
                continue;
            }
            if (str_contains($item, '=')) {
                [$key, $value] = explode('=', $item, 2);
                $result[trim($key)] = trim($value);
            } else {
                $result[trim($item)] = '';
            }
        }
        return $result;
    }

    /**
     * @return list<array{name: mixed, target: mixed, mode: mixed}>
     */
    private function normalizeSecretsOrConfigs(mixed $items): array
    {
        $result = [];
        foreach ((array) $items as $item) {
            if (is_string($item)) {
                $result[] = ['name' => $item, 'target' => null, 'mode' => '0444'];
            } elseif (is_array($item)) {
                $result[] = [
                    'name' => $item['source'] ?? ($item['name'] ?? null),
                    'target' => $item['target'] ?? null,
                    'mode' => $item['mode'] ?? '0444',
                ];
            }
        }
        return $result;
    }

    /**
     * @return list<array{host: ?string, container: mixed, mode: string}>
     */
    private function normalizeVolumes(mixed $volumes): array
    {
        $result = [];
        foreach ((array) $volumes as $volume) {
            if (is_string($volume)) {
                $parts = explode(':', $volume);
                if (count($parts) === 1) {
                    $result[] = ['host' => null, 'container' => $parts[0], 'mode' => 'rw'];
                } elseif (count($parts) === 2) {
                    $result[] = ['host' => $parts[0], 'container' => $parts[1], 'mode' => 'rw'];
                } else {
                    $result[] = ['host' => $parts[0], 'container' => $parts[1], 'mode' => $parts[2]];
                }
            } elseif (is_array($volume)) {
                $result[] = [
                    'host' => $volume['source'] ?? null,
                    'container' => $volume['target'] ?? null,
                    'mode' => !empty($volume['read_only']) ? 'ro' : 'rw',
                ];
            }
        }
        return $result;
    }

    /**
     * @return list<array{host: string, container: string, protocol: string}>
     */
    private function normalizePorts(mixed $ports): array
    {
        $result = [];
        foreach ((array) $ports as $port) {
            if (is_int($port) || is_float($port)) {
                $value = (string) (int) $port;
                $result[] = ['host' => $value, 'container' => $value, 'protocol' => 'tcp'];
            } elseif (is_string($port)) {
                $protocol = 'tcp';
                if (str_contains($port, '/')) {
                    $position = strrpos($port, '/');
                    $protocol = substr($port, $position + 1);
                    $port = substr($port, 0, $position);
                }
                $parts = explode(':', $port);
                if (count($parts) === 1) {
                    $result = [...$result, ...$this->expandPortRange($parts[0], $parts[0], $protocol)];
                } elseif (count($parts) === 2) {
                    $result = [...$result, ...$this->expandPortRange($parts[0], $parts[1], $protocol)];
                } elseif (count($parts) === 3) {
                    $result = [...$result, ...$this->expandPortRange($parts[1], $parts[2], $protocol)];
                }
            } elseif (is_array($port)) {
                $target = $port['target'] ?? null;
                $published = $port['published'] ?? $target;
                $result = [...$result, ...$this->expandPortRange((string) $published, (string) $target, (string) ($port['protocol'] ?? 'tcp'))];
            }
        }
        return $result;
    }

    /**
     * @return list<array{host: string, container: string, protocol: string}>
     */
    private function expandPortRange(string $hostSpec, string $containerSpec, string $protocol): array
    {
        $hostPorts = $this->parsePortRange($hostSpec);
        $containerPorts = $this->parsePortRange($containerSpec);
        if (count($hostPorts) !== count($containerPorts)) {
            throw new \InvalidArgumentException("Port range mismatch: {$hostSpec} vs {$containerSpec}");
        }
        $result = [];
        foreach ($hostPorts as $index => $host) {
            $result[] = ['host' => $host, 'container' => $containerPorts[$index], 'protocol' => $protocol];
        }
        return $result;
    }

    /**
     * @return list<string>
     */
    private function parsePortRange(string $spec): array
    {
        if (str_contains($spec, '-')) {
            [$start, $end] = explode('-', $spec, 2);
            if (preg_match('/^\d+$/', $start) !== 1 || preg_match('/^\d+$/', $end) !== 1) {
                throw new \InvalidArgumentException("invalid port range: {$spec}");
            }
            return array_map(static fn (int $port): string => (string) $port, range((int) $start, (int) $end));
        }
        return [$spec];
    }

    /**
     * @return list<array{name: string, condition: string}>
     */
    private function normalizeDepends(mixed $depends): array
    {
        if ($depends === null) {
            return [];
        }
        if (is_array($depends) && array_is_list($depends)) {
            $result = [];
            foreach ($depends as $name) {
                $result[] = ['name' => (string) $name, 'condition' => 'service_started'];
            }
            return $result;
        }
        if (is_array($depends)) {
            $result = [];
            foreach ($depends as $name => $value) {
                $condition = 'service_started';
                if (is_array($value)) {
                    $condition = $value['condition'] ?? 'service_started';
                }
                $result[] = ['name' => (string) $name, 'condition' => $condition];
            }
            return $result;
        }
        return [];
    }

    /**
     * @return list<string>
     */
    public function getServiceNames(): array
    {
        return array_keys($this->services);
    }

    /**
     * @return list<string>
     */
    public function getStartupOrder(): array
    {
        $graph = [];
        $inDegree = [];
        $allServices = array_keys($this->services);
        $allSet = array_fill_keys($allServices, true);

        foreach ($this->services as $name => $service) {
            $inDegree[$name] ??= 0;
            foreach ($service['depends_on'] as $dep) {
                $depName = $dep['name'];
                if (!isset($allSet[$depName])) {
                    throw new \InvalidArgumentException(
                        "Service '{$name}' depends on non-existent service '{$depName}'"
                    );
                }
                $graph[$depName][$name] = true;
                $inDegree[$name]++;
            }
        }

        $queue = [];
        foreach ($allServices as $name) {
            if (($inDegree[$name] ?? 0) === 0) {
                $queue[] = $name;
            }
        }
        $order = [];
        while ($queue !== []) {
            sort($queue, SORT_STRING);
            $node = array_shift($queue);
            $order[] = $node;
            $neighbors = array_keys($graph[$node] ?? []);
            sort($neighbors, SORT_STRING);
            foreach ($neighbors as $neighbor) {
                $inDegree[$neighbor]--;
                if ($inDegree[$neighbor] === 0) {
                    $queue[] = $neighbor;
                }
            }
        }

        if (count($order) !== count($allServices)) {
            throw new \InvalidArgumentException('Circular dependency detected!');
        }
        return $order;
    }

    /**
     * @return list<array{name: string, condition: string}>
     */
    public function getDependsOn(string $serviceName): array
    {
        return $this->services[$serviceName]['depends_on'] ?? [];
    }

    /**
     * @return list<string>
     */
    public function getDependsOnNames(string $serviceName): array
    {
        return array_map(static fn (array $dep): string => $dep['name'], $this->getDependsOn($serviceName));
    }

    public static function parseDuration(mixed $value): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        $text = trim((string) $value);
        $number = static function (string $part): float {
            if (preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/', $part) !== 1) {
                throw new \InvalidArgumentException("invalid duration: {$part}");
            }
            return (float) $part;
        };
        if (str_ends_with($text, 'ms')) {
            return $number(substr($text, 0, -2)) / 1000;
        }
        if (str_ends_with($text, 's')) {
            return $number(substr($text, 0, -1));
        }
        if (str_ends_with($text, 'm')) {
            return $number(substr($text, 0, -1)) * 60;
        }
        if (str_ends_with($text, 'h')) {
            return $number(substr($text, 0, -1)) * 3600;
        }
        return $number($text);
    }
}
