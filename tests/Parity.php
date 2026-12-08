<?php

declare(strict_types=1);

namespace DockerHandler\Tests;

use DockerHandler\Util\Paths;
use DockerHandler\Util\Shell;
use Symfony\Component\Yaml\Yaml;

/**
 * Canonicalizers used to compare compose documents with `docker compose config`.
 */
final class Parity
{
    /**
     * Return effective resolver values from a container resolv.conf.
     *
     * @return array{0: list<string>, 1: list<string>, 2: list<string>}
     */
    public static function resolverSettings(string $text): array
    {
        $nameservers = [];
        $search = [];
        $options = [];
        $extServers = [];

        foreach (preg_split('/\R/', $text) ?: [] as $raw) {
            $line = trim($raw);
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '#')) {
                if (preg_match('/ExtServers:\s*\[([^\]]*)\]/', $line, $match) === 1) {
                    $extServers = preg_split('/\s+/', trim($match[1])) ?: [];
                    $extServers = array_values(array_filter($extServers, static fn (string $item): bool => $item !== ''));
                }
                continue;
            }
            $parts = preg_split('/\s+/', $line) ?: [];
            if (($parts[0] ?? '') === 'nameserver' && count($parts) > 1) {
                if ($parts[1] !== '127.0.0.11') {
                    $nameservers[] = $parts[1];
                }
            } elseif (($parts[0] ?? '') === 'search') {
                $search = array_slice($parts, 1);
            } elseif (($parts[0] ?? '') === 'options') {
                $options = array_slice($parts, 1);
            }
        }

        if ($extServers !== []) {
            $nameservers = $extServers;
        }
        return [$nameservers, $search, $options];
    }

    public static function dockerConfig(string $directory, array $files = ['compose.yaml'], array $env = []): array
    {
        $argv = ['docker', 'compose'];
        foreach ($files as $file) {
            $argv[] = '-f';
            $argv[] = $directory . '/' . $file;
        }
        $argv[] = 'config';
        $argv[] = '--format';
        $argv[] = 'json';

        $processEnv = null;
        if ($env !== []) {
            $baseEnv = getenv();
            $processEnv = array_merge(is_array($baseEnv) ? $baseEnv : [], $env);
        }

        $result = \DockerHandler\Util\Process::run(
            $argv,
            $directory,
            $processEnv,
            true,
            60.0
        );
        if ($result->exitCode !== 0) {
            $detail = $result->stderr !== '' ? $result->stderr : $result->stdout;
            if (str_contains($detail, 'format') && (str_contains($detail, 'unknown') || str_contains($detail, 'not defined'))) {
                $fallback = array_slice($argv, 0, -3);
                $fallbackResult = \DockerHandler\Util\Process::run(
                    $fallback,
                    $directory,
                    $processEnv,
                    true,
                    60.0
                );
                if ($fallbackResult->exitCode === 0) {
                    return Yaml::parse($fallbackResult->stdout) ?? [];
                }
            }
            throw new \RuntimeException(
                "docker compose config failed:\n" . $detail
            );
        }

        try {
            $decoded = json_decode($result->stdout, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \RuntimeException('cannot parse docker compose config JSON: ' . $error->getMessage(), 0, $error);
        }
        return is_array($decoded) ? $decoded : [];
    }

    public static function filterLike(mixed $value, mixed $template): mixed
    {
        if (!is_array($template) || !is_array($value)) {
            return $value;
        }
        if ($template === []) {
            return [];
        }
        if (self::isMapping($template) && self::isMapping($value)) {
            $result = [];
            foreach ($template as $key => $item) {
                if (array_key_exists($key, $value)) {
                    $result[$key] = self::filterLike($value[$key], $item);
                }
            }
            return $result;
        }
        if (array_is_list($template) && array_is_list($value) && count($template) === count($value)) {
            $result = [];
            foreach ($template as $index => $item) {
                $result[] = self::filterLike($value[$index], $item);
            }
            return $result;
        }
        return $value;
    }

    /**
     * Recursively sort mapping keys while preserving list order. Compose maps
     * are unordered; Python's dict equality ignores key order, PHP's === does not.
     */
    public static function sortMaps(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::sortMaps($item), $value);
        }
        ksort($value, SORT_STRING);
        foreach ($value as $key => $item) {
            $value[$key] = self::sortMaps($item);
        }
        return $value;
    }

    public static function canonical(string $field, mixed $value, string $directory): mixed
    {
        return match ($field) {
            'environment', 'labels', 'sysctls' => self::mapping($value),
            'logging' => self::logging($value),
            'ulimits' => self::ulimits($value),
            'cap_drop', 'device_cgroup_rules', 'expose', 'external_links',
            'security_opt', 'dns_search', 'tmpfs' => is_array($value)
                ? array_map(static fn (mixed $item): string => self::pythonStr($item), array_values($value))
                : $value,
            'command' => self::command($value),
            'ports' => self::ports($value),
            'volumes' => self::volumes($value, $directory),
            'devices' => self::devices($value),
            'configs', 'secrets' => self::refs($value, $field),
            'extra_hosts' => self::buildExtraHosts($value),
            'healthcheck' => self::healthcheck($value),
            'build' => self::build($value, $directory),
            'deploy' => self::deploy($value),
            'develop' => self::develop($value, $directory),
            'depends_on' => self::dependsOn($value),
            'networks' => self::networks($value),
            'blkio_config' => self::blkio($value),
            default => $value,
        };
    }

    private static function isMapping(mixed $value): bool
    {
        return is_array($value) && (!array_is_list($value) || $value === []);
    }

    private static function pythonStr(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'True' : 'False';
        }
        return (string) $value;
    }

    private static function mapping(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        if (self::isMapping($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[(string) $key] = $item === null ? '' : self::pythonStr($item);
            }
            return $result;
        }
        $result = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                continue;
            }
            $position = strpos($item, '=');
            $key = trim($position === false ? $item : substr($item, 0, $position));
            $result[$key] = $position === false ? '' : substr($item, $position + 1);
        }
        return $result;
    }

    private static function logging(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $result = [];
        if (array_key_exists('driver', $value)) {
            $result['driver'] = $value['driver'];
        }
        if (array_key_exists('options', $value)) {
            $result['options'] = self::mapping($value['options']);
        }
        return $result;
    }

    private static function ulimits(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $entry = [];
                foreach (['soft', 'hard'] as $name) {
                    if (array_key_exists($name, $item)) {
                        $entry[$name] = $item[$name];
                    }
                }
                $result[$key] = $entry;
            } elseif (is_int($item)) {
                $result[$key] = $item === 0 ? [] : ['soft' => $item, 'hard' => $item];
            } else {
                $result[$key] = $item;
            }
        }
        return $result;
    }

    private static function command(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(
                static fn (mixed $item): string => str_replace('$$', '$', self::pythonStr($item)),
                array_values($value)
            );
        }
        if (is_string($value)) {
            return array_map(
                static fn (string $item): string => str_replace('$$', '$', $item),
                Shell::split($value)
            );
        }
        return $value;
    }

    private static function path(mixed $value, string $directory): mixed
    {
        if (!is_string($value) || str_contains($value, '://')) {
            return $value;
        }
        $path = Paths::expandUser($value);
        if (!Paths::isAbsolute($path)) {
            $path = $directory . '/' . $path;
        }
        return Paths::resolve($path);
    }

    private static function ports(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $result = [];
        foreach ($value as $item) {
            $result[] = self::portKey($item) ?? self::pythonStr($item);
        }
        sort($result, SORT_STRING);
        return $result;
    }

    private static function portKey(mixed $item): ?string
    {
        if (is_array($item)) {
            $ip = self::pythonStr($item['host_ip'] ?? '');
            $target = self::pythonStr($item['target'] ?? '');
            $published = self::pythonStr($item['published'] ?? '');
            $protocol = strtolower((string) (($item['protocol'] ?? 'tcp') ?: 'tcp'));
            return "{$ip}|{$published}|{$target}|{$protocol}";
        }
        if (!is_string($item)) {
            return null;
        }

        $spec = $item;
        $protocol = 'tcp';
        $position = strrpos($spec, '/');
        if ($position !== false) {
            $protocol = substr($spec, $position + 1);
            $spec = substr($spec, 0, $position);
        }
        $parts = explode(':', $spec);
        if (count($parts) === 1) {
            [$ip, $published, $target] = ['', '', $parts[0]];
        } elseif (count($parts) === 2) {
            [$ip, $published, $target] = ['', $parts[0], $parts[1]];
        } elseif (count($parts) === 3) {
            [$ip, $published, $target] = $parts;
        } else {
            return null;
        }
        return "{$ip}|{$published}|{$target}|" . strtolower($protocol);
    }

    private static function volumes(mixed $value, string $directory): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $result = [];
        foreach ($value as $item) {
            if (is_string($item)) {
                $parts = explode(':', $item);
                if (count($parts) >= 2) {
                    $source = $parts[0];
                    $target = $parts[1];
                    $mode = $parts[2] ?? 'rw';
                    if (str_starts_with($source, './') || str_starts_with($source, '../') || str_starts_with($source, '~') || str_starts_with($source, '/')) {
                        $source = self::path($source, $directory);
                    }
                    $result[] = [$source, $target, $mode];
                } else {
                    $result[] = [null, $item, 'rw'];
                }
            } elseif (is_array($item)) {
                $source = $item['source'] ?? null;
                if (is_string($source) && (str_starts_with($source, './') || str_starts_with($source, '../') || str_starts_with($source, '~') || str_starts_with($source, '/'))) {
                    $source = self::path($source, $directory);
                }
                $result[] = [$source, $item['target'] ?? null, !empty($item['read_only']) ? 'ro' : 'rw'];
            }
        }
        return $result;
    }

    private static function refs(mixed $value, string $kind): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $prefix = $kind === 'secrets' ? '/run/secrets/' : '/';
        $result = [];
        foreach ($value as $item) {
            if (is_string($item)) {
                $result[] = [$item, $prefix . $item];
            } elseif (is_array($item)) {
                $source = $item['source'] ?? null;
                $target = $item['target'] ?? null;
                if (!$target && is_string($source)) {
                    $target = $prefix . $source;
                }
                $result[] = [$source, $target];
            }
        }
        usort($result, static fn (array $a, array $b): int => strcmp(
            json_encode($a, JSON_THROW_ON_ERROR),
            json_encode($b, JSON_THROW_ON_ERROR)
        ));
        return $result;
    }

    private static function buildExtraHosts(mixed $value): mixed
    {
        if (self::isMapping($value)) {
            $pairs = [];
            foreach ($value as $host => $ip) {
                $pairs[] = [self::pythonStr($host), self::pythonStr($ip)];
            }
            return self::sortPairs($pairs);
        }
        if (is_array($value)) {
            $pairs = [];
            foreach ($value as $item) {
                if (!is_string($item)) {
                    continue;
                }
                $separator = str_contains($item, '=') ? '=' : ':';
                $position = strpos($item, $separator);
                if ($position === false) {
                    $pairs[] = [trim($item), ''];
                } else {
                    $pairs[] = [trim(substr($item, 0, $position)), trim(substr($item, $position + 1))];
                }
            }
            return self::sortPairs($pairs);
        }
        return $value;
    }

    /**
     * @param list<array{0: string, 1: string}> $pairs
     * @return list<array{0: string, 1: string}>
     */
    private static function sortPairs(array $pairs): array
    {
        usort($pairs, static fn (array $a, array $b): int => strcmp(
            $a[0] . "\0" . $a[1],
            $b[0] . "\0" . $b[1]
        ));
        return $pairs;
    }

    private static function healthcheck(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $result = [];
        foreach (['test', 'interval', 'timeout', 'retries', 'disable'] as $key) {
            if (array_key_exists($key, $value)) {
                $result[$key] = $value[$key];
            }
        }
        return $result;
    }

    private static function build(mixed $value, string $directory): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $result = [];
        if (array_key_exists('context', $value)) {
            $result['context'] = self::path($value['context'], $directory);
        }
        $result['dockerfile'] = $value['dockerfile'] ?? 'Dockerfile';
        foreach (['args', 'labels'] as $key) {
            if (array_key_exists($key, $value)) {
                $result[$key] = self::mapping($value[$key]);
            }
        }
        if (array_key_exists('extra_hosts', $value)) {
            $result['extra_hosts'] = self::buildExtraHosts($value['extra_hosts']);
        }
        $additional = $value['additional_contexts'] ?? null;
        if (is_array($additional) && self::isMapping($additional)) {
            $mapped = [];
            foreach ($additional as $key => $item) {
                $mapped[$key] = is_string($item) ? self::path($item, $directory) : $item;
            }
            $result['additional_contexts'] = $mapped;
        }
        return $result;
    }

    private static function bytes(mixed $value): mixed
    {
        if (is_bool($value) || is_int($value)) {
            return $value;
        }
        $text = strtolower(trim(self::pythonStr($value)));
        if (preg_match('/^[+-]?\d+$/', $text) === 1) {
            return (int) $text;
        }
        $units = [
            'k' => 1024,
            'kb' => 1024,
            'm' => 1024 ** 2,
            'mb' => 1024 ** 2,
            'g' => 1024 ** 3,
            'gb' => 1024 ** 3,
            't' => 1024 ** 4,
            'tb' => 1024 ** 4,
        ];
        uksort($units, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($units as $suffix => $multiplier) {
            if (!str_ends_with($text, $suffix)) {
                continue;
            }
            $number = substr($text, 0, -strlen($suffix));
            if (preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/', $number) === 1) {
                return (int) ((float) $number * $multiplier);
            }
            return $value;
        }
        return $value;
    }

    private static function deploy(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $result = [];
        if (array_key_exists('replicas', $value)) {
            $result['replicas'] = $value['replicas'];
        }
        if (array_key_exists('labels', $value)) {
            $result['labels'] = self::mapping($value['labels']);
        }
        foreach (['update_config', 'rollback_config', 'restart_policy'] as $key) {
            if (is_array($value[$key] ?? null)) {
                $result[$key] = $value[$key];
            }
        }
        $placement = $value['placement'] ?? null;
        if (is_array($placement)) {
            $projected = [];
            if (array_key_exists('constraints', $placement)) {
                $projected['constraints'] = array_values($placement['constraints']);
            }
            if (array_key_exists('preferences', $placement)) {
                $projected['preferences'] = array_values($placement['preferences']);
            }
            if ($projected !== []) {
                $result['placement'] = $projected;
            }
        }
        $resources = $value['resources'] ?? null;
        if (is_array($resources)) {
            $projected = [];
            $limits = $resources['limits'] ?? null;
            if (is_array($limits) && array_key_exists('memory', $limits)) {
                $projected['limits'] = ['memory' => self::bytes($limits['memory'])];
            }
            $reservations = $resources['reservations'] ?? null;
            if (is_array($reservations)) {
                $generic = $reservations['generic_resources'] ?? null;
                if (is_array($generic)) {
                    $projected['reservations'] = ['generic_resources' => array_values($generic)];
                }
            }
            if ($projected !== []) {
                $result['resources'] = $projected;
            }
        }
        return $result;
    }

    private static function develop(mixed $value, string $directory): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $watch = $value['watch'] ?? null;
        if (!is_array($watch) || !array_is_list($watch)) {
            return $value;
        }
        $result = [];
        foreach ($watch as $item) {
            if (!is_array($item)) {
                $result[] = $item;
                continue;
            }
            $copy = [];
            foreach (['action', 'path', 'target', 'ignore'] as $key) {
                if (array_key_exists($key, $item)) {
                    $copy[$key] = $item[$key];
                }
            }
            if (is_string($copy['path'] ?? null)) {
                $copy['path'] = self::path($copy['path'], $directory);
            }
            $result[] = $copy;
        }
        return ['watch' => $result];
    }

    private static function dependsOn(mixed $value): mixed
    {
        if (self::isMapping($value)) {
            $result = [];
            foreach ($value as $name => $item) {
                $result[$name] = is_array($item)
                    ? ($item['condition'] ?? 'service_started')
                    : 'service_started';
            }
            return $result;
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $item) {
                $result[self::pythonStr($item)] = 'service_started';
            }
            return $result;
        }
        return $value;
    }

    private static function networks(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $result = [];
        foreach ($value as $name => $item) {
            if (is_array($item)) {
                $aliases = $item['aliases'] ?? [];
                $aliases = is_array($aliases) ? array_map(static fn (mixed $alias): string => self::pythonStr($alias), array_values($aliases)) : [];
                sort($aliases, SORT_STRING);
                $result[$name] = ['aliases' => $aliases];
            } else {
                $result[$name] = [];
            }
        }
        return $result;
    }

    private static function devices(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $result = [];
        foreach ($value as $item) {
            if (is_string($item)) {
                $parts = explode(':', $item);
                $source = $parts[0] ?? '';
                $target = $parts[1] ?? $source;
                $permissions = $parts[2] ?? 'rwm';
                $result[] = [$source, $target, $permissions];
            } elseif (is_array($item)) {
                $result[] = [
                    $item['source'] ?? null,
                    $item['target'] ?? null,
                    $item['permissions'] ?? 'rwm',
                ];
            } else {
                $result[] = $item;
            }
        }
        return $result;
    }

    private static function blkio(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $result = [];
        foreach ($value as $section => $items) {
            if (!is_array($items)) {
                $result[$section] = $items;
                continue;
            }
            $entries = [];
            foreach ($items as $item) {
                if (!is_array($item)) {
                    $entries[] = $item;
                    continue;
                }
                $path = $item['path'] ?? ($item['Path'] ?? null);
                $rate = $item['rate'] ?? ($item['Rate'] ?? null);
                $entries[] = [$path, self::bytes($rate)];
            }
            $result[$section] = $entries;
        }
        return $result;
    }
}
