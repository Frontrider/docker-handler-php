<?php

declare(strict_types=1);

namespace DockerHandler\Compose;

use DockerHandler\Exception\ComposeModelError;
use DockerHandler\Util\MergeReset;
use DockerHandler\Util\Paths;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;

/**
 * Shared Compose YAML loading, interpolation and document merging.
 *
 * This is a direct port of the Python compose_model module.
 */
final class ComposeModel
{
    /** @var array<string, true> */
    private const EXTENDS_SEQUENCES = [
        'cap_add' => true,
        'cap_drop' => true,
        'deploy.placement.constraints' => true,
        'deploy.placement.preferences' => true,
        'deploy.resources.reservations.generic_resources' => true,
        'device_cgroup_rules' => true,
        'dns' => true,
        'dns_search' => true,
        'expose' => true,
        'external_links' => true,
        'ports' => true,
        'security_opt' => true,
        'tmpfs' => true,
    ];

    /** @var array<string, true> */
    private const EXTENDS_LIST_SEQUENCES = [
        'env_file' => true,
        'blkio_config.device_read_bps' => true,
        'blkio_config.device_read_iops' => true,
        'blkio_config.device_write_bps' => true,
        'blkio_config.device_write_iops' => true,
    ];

    /** @var array<string, true> */
    private const EXTENDS_MAPPING_LIKES = [
        'environment' => true,
        'labels' => true,
        'sysctls' => true,
        'depends_on' => true,
        'networks' => true,
        'build.args' => true,
        'build.labels' => true,
        'build.extra_hosts' => true,
    ];

    /** @var array<string, true> */
    private const EXTENDS_MAPPINGS = [
        'annotations' => true,
        'build.args' => true,
        'build.labels' => true,
        'build.extra_hosts' => true,
        'deploy.labels' => true,
        'deploy.update_config' => true,
        'deploy.rollback_config' => true,
        'deploy.restart_policy' => true,
        'deploy.resources.limits' => true,
        'environment' => true,
        'healthcheck' => true,
        'labels' => true,
        'sysctls' => true,
        'storage_opt' => true,
    ];

    /** @var array<string, true> */
    private const EXTENDS_CONTAINERS = [
        'build' => true,
        'deploy' => true,
        'deploy.placement' => true,
        'deploy.resources' => true,
        'deploy.resources.reservations' => true,
        'ulimits' => true,
        'blkio_config' => true,
    ];

    /** @var array<string, true> */
    private const EXTENDS_KEYED_LISTS = [
        'volumes' => true,
        'devices' => true,
        'configs' => true,
        'secrets' => true,
    ];

    /**
     * @param list<string> $extraFiles
     * @return array<string, string>
     */
    public static function loadEnvironment(string $projectDir, array $extraFiles = []): array
    {
        $environment = [];
        $fromProcess = getenv();
        if (is_array($fromProcess)) {
            foreach ($fromProcess as $key => $value) {
                if (is_string($key) && is_string($value)) {
                    $environment[$key] = $value;
                }
            }
        }

        $envFiles = [$projectDir . '/.env'];
        foreach ($extraFiles as $extra) {
            if ($extra === '') {
                continue;
            }
            $path = Paths::expandUser($extra);
            if (!Paths::isAbsolute($path)) {
                $path = $projectDir . '/' . $path;
            }
            $envFiles[] = Paths::resolve($path);
        }

        foreach ($envFiles as $envFile) {
            if (!is_file($envFile)) {
                continue;
            }
            $text = @file_get_contents($envFile);
            if ($text === false) {
                throw new ComposeModelError("cannot read env file {$envFile}");
            }
            foreach (preg_split('/\R/', $text) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                    continue;
                }
                [$key, $value] = explode('=', $line, 2);
                $key = trim($key);
                if ($key !== '' && !array_key_exists($key, $environment)) {
                    $environment[$key] = trim($value);
                }
            }
        }

        return $environment;
    }

    /**
     * @return array<string, mixed>
     */
    public static function loadYaml(string $path): array
    {
        $text = @file_get_contents($path);
        if ($text === false) {
            throw new ComposeModelError(
                "cannot read {$path}: check that the file is readable"
            );
        }
        return self::loadYamlText($text, $path);
    }

    /**
     * Merge two compose documents using Compose's merge/override rules.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    public static function mergeDocuments(array $base, array $override): array
    {
        $result = $base;
        foreach ($override as $key => $value) {
            if (
                $key === 'services'
                && isset($result['services'])
                && is_array($result['services'])
                && is_array($value)
            ) {
                $services = $result['services'];
                foreach ($value as $name => $service) {
                    if (array_key_exists($name, $services)) {
                        $services[$name] = self::mergeService($services[$name], $service, true);
                    } elseif (!self::isReset($service)) {
                        $services[$name] = self::normalizeTags($service);
                    }
                }
                $result['services'] = $services;
                continue;
            }

            $merged = self::mergeDocumentValue(
                array_key_exists($key, $result) ? $result[$key] : null,
                $value
            );
            if ($merged instanceof MergeReset) {
                unset($result[$key]);
            } else {
                $result[$key] = $merged;
            }
        }
        return $result;
    }

    private static function mergeDocumentValue(mixed $current, mixed $incoming): mixed
    {
        if (self::isReset($incoming)) {
            return MergeReset::instance();
        }
        if (self::isOverride($incoming)) {
            return self::normalizeTags(self::tagValue($incoming));
        }

        $current = self::normalizeTags($current);
        if ($current instanceof MergeReset) {
            return self::normalizeTags($incoming);
        }
        if (self::isList($current) && self::isList($incoming)) {
            $result = [];
            foreach ([...$current, ...$incoming] as $item) {
                $result[] = self::normalizeTags($item);
            }
            return $result;
        }
        if (self::isMap($current) && self::isMap($incoming)) {
            $result = $current;
            foreach ($incoming as $key => $value) {
                $merged = self::mergeDocumentValue(
                    array_key_exists($key, $result) ? $result[$key] : null,
                    $value
                );
                if ($merged instanceof MergeReset) {
                    unset($result[$key]);
                } else {
                    $result[$key] = $merged;
                }
            }
            return $result;
        }
        return self::normalizeTags($incoming);
    }

    /**
     * @param list<string> $filepaths
     * @param list<string> $envFiles
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    public static function loadComposeFiles(
        array $filepaths,
        string $projectDir,
        array $envFiles = []
    ): array {
        $env = self::loadEnvironment($projectDir, $envFiles);
        $cache = [];
        $merged = [];
        foreach ($filepaths as $filepath) {
            $document = self::loadDocument($filepath, $env, $cache);
            $document = self::resolveExtends($document, $filepath, $env, $cache, $projectDir);
            $merged = self::mergeDocuments($merged, $document);
        }
        $merged = self::normalizeTags($merged);
        if ($filepaths !== []) {
            self::validateComposeModel($merged, (string) end($filepaths));
        }
        return [$merged, $env];
    }

    /**
     * @param array<string, mixed> $document
     */
    public static function validateComposeModel(array $document, string $sourcePath): void
    {
        $services = $document['services'] ?? null;
        if (!is_array($services)) {
            return;
        }

        $volumes = self::resourceNames($document, 'volumes', $sourcePath);
        $networks = self::resourceNames($document, 'networks', $sourcePath);
        $configs = self::resourceNames($document, 'configs', $sourcePath);
        $secrets = self::resourceNames($document, 'secrets', $sourcePath);

        foreach ($services as $name => $service) {
            if (!is_array($service)) {
                continue;
            }
            self::validateServiceVolumes((string) $name, $service, $volumes, $sourcePath);
            self::validateServiceNetworks((string) $name, $service, $networks, $sourcePath);
            self::validateServiceRefs((string) $name, $service, 'configs', $configs, $sourcePath);
            self::validateServiceRefs((string) $name, $service, 'secrets', $secrets, $sourcePath);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function resourceNames(array $document, string $section, string $sourcePath): array
    {
        $value = $document[$section] ?? null;
        if ($value === null) {
            return [];
        }
        if (!is_array($value)) {
            throw new ComposeModelError(
                "{$sourcePath}: top-level '{$section}' must be a mapping"
            );
        }
        $result = [];
        foreach ($value as $name => $item) {
            $result[(string) $name] = $item;
        }
        return $result;
    }

    private static function validateServiceVolumes(
        string $serviceName,
        array $service,
        array $volumes,
        string $sourcePath
    ): void {
        $items = $service['volumes'] ?? null;
        if (!is_array($items) || !self::isList($items)) {
            return;
        }

        foreach ($items as $item) {
            if (is_string($item)) {
                $parts = explode(':', $item);
                if (count($parts) < 2) {
                    continue;
                }
                $source = $parts[0];
            } elseif (is_array($item)) {
                $type = $item['type'] ?? null;
                if ($type !== null && $type !== 'volume') {
                    continue;
                }
                $source = $item['source'] ?? null;
            } else {
                continue;
            }

            if (!is_string($source) || $source === '') {
                continue;
            }
            if (str_starts_with($source, '/') || str_starts_with($source, '.') || str_starts_with($source, '~')) {
                continue;
            }
            if (!array_key_exists($source, $volumes)) {
                throw new ComposeModelError(
                    "{$sourcePath}: service '{$serviceName}' refers to undefined volume '{$source}'"
                );
            }
        }
    }

    private static function validateServiceNetworks(
        string $serviceName,
        array $service,
        array $networks,
        string $sourcePath
    ): void {
        if (!empty($service['network_mode'])) {
            return;
        }
        $value = $service['networks'] ?? null;
        if ($value === null) {
            return;
        }
        if (is_string($value)) {
            $names = [$value];
        } elseif (is_array($value)) {
            $names = self::isList($value) ? $value : array_keys($value);
        } else {
            return;
        }

        foreach ($names as $name) {
            $name = (string) $name;
            if ($name === 'default') {
                continue;
            }
            if (!array_key_exists($name, $networks)) {
                throw new ComposeModelError(
                    "{$sourcePath}: service '{$serviceName}' refers to undefined network '{$name}'"
                );
            }
        }
    }

    private static function validateServiceRefs(
        string $serviceName,
        array $service,
        string $section,
        array $declared,
        string $sourcePath
    ): void {
        $items = $service[$section] ?? null;
        if (!is_array($items) || !self::isList($items)) {
            return;
        }

        foreach ($items as $item) {
            if (is_string($item)) {
                $source = $item;
            } elseif (is_array($item)) {
                $source = $item['source'] ?? ($item['name'] ?? null);
            } else {
                continue;
            }
            if (is_string($source) && $source !== '' && !array_key_exists($source, $declared)) {
                $singular = substr($section, 0, -1);
                throw new ComposeModelError(
                    "{$sourcePath}: service '{$serviceName}' refers to undefined {$singular} '{$source}'"
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, string> $env
     * @param array<string, array<string, mixed>> $cache
     * @return array<string, mixed>
     */
    public static function resolveExtends(
        array $document,
        string $sourcePath,
        array $env,
        array &$cache,
        string $baseDir
    ): array {
        $services = $document['services'] ?? null;
        if (!is_array($services)) {
            return $document;
        }

        $result = $document;
        $result['services'] = [];
        foreach ($services as $name => $service) {
            $result['services'][$name] = self::resolveService(
                (string) $name,
                $service,
                $sourcePath,
                $env,
                $cache,
                [],
                $baseDir
            );
        }
        return $result;
    }

    /**
     * @param array<string, string> $env
     * @param array<string, array<string, mixed>> $cache
     * @param list<string> $stack
     */
    private static function resolveService(
        string $name,
        mixed $service,
        string $sourcePath,
        array $env,
        array &$cache,
        array $stack,
        string $baseDir
    ): mixed {
        if (!is_array($service)) {
            return $service;
        }

        $marker = Paths::resolve($sourcePath) . ':' . $name;
        $extends = $service['extends'] ?? null;
        if ($extends === null) {
            return $service;
        }

        if (in_array($marker, $stack, true)) {
            $chain = implode(' -> ', array_map(
                static fn (string $item): string => $item,
                [...$stack, $marker]
            ));
            throw new ComposeModelError("compose extends cycle: {$chain}");
        }

        [$baseFile, $baseName] = self::extendsTarget($extends, $sourcePath, $baseDir);
        $baseDocument = self::loadDocument($baseFile, $env, $cache);
        $baseServices = $baseDocument['services'] ?? null;
        if (!is_array($baseServices) || !array_key_exists($baseName, $baseServices)) {
            throw new ComposeModelError(
                "{$sourcePath}: extended service '{$baseName}' was not found in {$baseFile}"
            );
        }

        $baseService = self::resolveService(
            $baseName,
            $baseServices[$baseName],
            $baseFile,
            $env,
            $cache,
            [...$stack, $marker],
            $baseDir
        );
        $baseService = self::rebaseServicePaths($baseService, dirname($baseFile));

        $child = $service;
        unset($child['extends']);
        return self::mergeService($baseService, $child);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function extendsTarget(mixed $extends, string $sourcePath, string $baseDir): array
    {
        if (is_string($extends)) {
            if (trim($extends) === '') {
                throw new ComposeModelError(
                    "{$sourcePath}: extends service name must not be empty"
                );
            }
            return [Paths::resolve($sourcePath), trim($extends)];
        }

        if (!is_array($extends)) {
            throw new ComposeModelError(
                "{$sourcePath}: extends must be a service name or a mapping with 'service' and optional 'file'"
            );
        }

        $service = $extends['service'] ?? null;
        if (!is_string($service) || trim($service) === '') {
            throw new ComposeModelError(
                "{$sourcePath}: extends mapping requires a non-empty 'service'"
            );
        }

        $rawFile = $extends['file'] ?? null;
        if ($rawFile === null) {
            return [Paths::resolve($sourcePath), trim($service)];
        }
        if (!is_string($rawFile) || trim($rawFile) === '') {
            throw new ComposeModelError(
                "{$sourcePath}: extends 'file' must be a non-empty path"
            );
        }

        $path = Paths::expandUser(trim($rawFile));
        if (!Paths::isAbsolute($path)) {
            $path = dirname($sourcePath) . '/' . $path;
        }
        return [Paths::resolve($path), trim($service)];
    }

    /**
     * @param array<string, string> $env
     * @param array<string, array<string, mixed>> $cache
     * @return array<string, mixed>
     */
    private static function loadDocument(string $path, array $env, array &$cache): array
    {
        $source = Paths::resolve($path);
        if (array_key_exists($source, $cache)) {
            return $cache[$source];
        }

        $rawText = @file_get_contents($source);
        if ($rawText === false) {
            throw new ComposeModelError(
                "cannot read {$source}: check that the file is readable"
            );
        }
        $document = self::loadYamlText(self::interpolateString($rawText, $env), $source);
        $cache[$source] = $document;
        return $document;
    }

    private static function rebaseServicePaths(mixed $service, string $baseDir): mixed
    {
        if (!is_array($service)) {
            return $service;
        }

        $result = $service;
        if (array_key_exists('env_file', $result)) {
            $result['env_file'] = self::rebaseEnvFile($result['env_file'], $baseDir);
        }
        if (array_key_exists('label_file', $result)) {
            $result['label_file'] = self::rebaseFileValue($result['label_file'], $baseDir);
        }
        if (array_key_exists('volumes', $result)) {
            $result['volumes'] = self::rebaseVolumes($result['volumes'], $baseDir);
        }
        if (array_key_exists('build', $result)) {
            $result['build'] = self::rebaseBuild($result['build'], $baseDir);
        }
        if (array_key_exists('develop', $result)) {
            $result['develop'] = self::rebaseDevelop($result['develop'], $baseDir);
        }
        return $result;
    }

    private static function rebaseEnvFile(mixed $value, string $baseDir): mixed
    {
        if (is_string($value)) {
            return self::rebasePathValue($value, $baseDir);
        }
        if (is_array($value) && self::isList($value)) {
            return array_map(
                static fn (mixed $item): mixed => self::rebaseEnvFile($item, $baseDir),
                $value
            );
        }
        if (is_array($value) && is_string($value['path'] ?? null)) {
            $result = $value;
            $result['path'] = self::rebasePathValue($result['path'], $baseDir);
            return $result;
        }
        return $value;
    }

    private static function rebaseFileValue(mixed $value, string $baseDir): mixed
    {
        if (is_string($value)) {
            return self::rebasePathValue($value, $baseDir);
        }
        if (is_array($value) && self::isList($value)) {
            return array_map(
                static fn (mixed $item): mixed => self::rebaseFileValue($item, $baseDir),
                $value
            );
        }
        return $value;
    }

    private static function rebaseVolumes(mixed $value, string $baseDir): mixed
    {
        if (!is_array($value) || !self::isList($value)) {
            return $value;
        }

        $result = [];
        foreach ($value as $item) {
            if (is_string($item)) {
                $parts = explode(':', $item);
                if (count($parts) >= 2 && self::isExplicitRelative($parts[0])) {
                    $parts[0] = self::rebasePathValue($parts[0], $baseDir);
                    $item = implode(':', $parts);
                }
                $result[] = $item;
            } elseif (is_array($item)) {
                $source = $item['source'] ?? null;
                if (is_string($source) && self::isExplicitRelative($source)) {
                    $copyItem = $item;
                    $copyItem['source'] = self::rebasePathValue($source, $baseDir);
                    $result[] = $copyItem;
                } else {
                    $result[] = $item;
                }
            } else {
                $result[] = $item;
            }
        }
        return $result;
    }

    private static function rebaseBuild(mixed $value, string $baseDir): mixed
    {
        if (is_string($value)) {
            return self::rebasePathValue($value, $baseDir);
        }
        if (!is_array($value)) {
            return $value;
        }

        $result = $value;
        if (is_string($result['context'] ?? null)) {
            $result['context'] = self::rebasePathValue($result['context'], $baseDir);
        }

        $additional = $result['additional_contexts'] ?? null;
        if (is_array($additional) && !self::isList($additional)) {
            $mapped = [];
            foreach ($additional as $key => $item) {
                $mapped[$key] = self::rebaseAdditionalContext($item, $baseDir);
            }
            $result['additional_contexts'] = $mapped;
        } elseif (is_array($additional)) {
            $result['additional_contexts'] = array_map(
                static fn (mixed $item): mixed => self::rebaseAdditionalContext($item, $baseDir),
                $additional
            );
        }
        return $result;
    }

    private static function rebaseAdditionalContext(mixed $value, string $baseDir): mixed
    {
        if (!is_string($value)) {
            return $value;
        }
        if (str_contains($value, '=')) {
            [$name, $path] = explode('=', $value, 2);
            if (self::isExplicitRelative($path)) {
                return $name . '=' . self::rebasePathValue($path, $baseDir);
            }
            return $value;
        }
        if (self::isExplicitRelative($value)) {
            return self::rebasePathValue($value, $baseDir);
        }
        return $value;
    }

    private static function rebaseDevelop(mixed $value, string $baseDir): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $result = $value;
        $watch = $result['watch'] ?? null;
        if (is_array($watch) && self::isList($watch)) {
            foreach ($watch as $index => $item) {
                if (is_array($item) && is_string($item['path'] ?? null)) {
                    $result['watch'][$index]['path'] = self::rebasePathValue($item['path'], $baseDir);
                }
            }
        }
        return $result;
    }

    private static function isExplicitRelative(string $value): bool
    {
        return str_starts_with($value, '~')
            || str_starts_with($value, './')
            || str_starts_with($value, '../')
            || in_array($value, ['.', '..', '~'], true);
    }

    private static function rebasePathValue(string $value, string $baseDir): string
    {
        if (str_contains($value, '://')) {
            return $value;
        }
        $path = Paths::expandUser($value);
        if (!Paths::isAbsolute($path)) {
            $path = $baseDir . '/' . $path;
        }
        return Paths::resolve($path);
    }

    /**
     * @return array<string, mixed>
     */
    private static function mergeService(mixed $base, mixed $override, bool $multiFile = false): array
    {
        return self::mergeTree($base, $override, [], $multiFile);
    }

    /**
     * @param list<string> $path
     * @return array<string, mixed>
     */
    private static function mergeTree(mixed $base, mixed $override, array $path, bool $multiFile = false): array
    {
        if (!is_array($override)) {
            $normalized = self::normalizeTags($override);
            return is_array($normalized) ? $normalized : [];
        }

        if (!is_array($base)) {
            $base = [];
        }

        $result = $base;
        foreach ($override as $key => $value) {
            $key = (string) $key;
            if ($path === [] && $key === 'extends') {
                continue;
            }

            $childPath = [...$path, $key];
            if (!array_key_exists($key, $result)) {
                if (self::isReset($value)) {
                    continue;
                }
                $normalized = self::normalizeTags($value);
                if (!$normalized instanceof MergeReset) {
                    $result[$key] = $normalized;
                }
                continue;
            }

            $merged = self::mergeValue($result[$key], $value, $childPath, $multiFile);
            if ($merged instanceof MergeReset) {
                unset($result[$key]);
            } else {
                $result[$key] = $merged;
            }
        }
        return $result;
    }

    /**
     * @param list<string> $path
     */
    private static function mergeValue(mixed $current, mixed $incoming, array $path, bool $multiFile = false): mixed
    {
        if (self::isReset($incoming)) {
            return MergeReset::instance();
        }
        if (self::isOverride($incoming)) {
            return self::normalizeTags(self::tagValue($incoming));
        }

        $current = self::normalizeTags($current);
        if ($current instanceof MergeReset) {
            return self::normalizeTags($incoming);
        }

        $dotted = implode('.', $path);
        if ($dotted === 'extra_hosts') {
            return self::appendExtraHosts($current, $incoming);
        }
        if ($dotted === 'logging') {
            return self::mergeLogging($current, $incoming);
        }
        if (
            $path !== []
            && $path[0] === 'ulimits'
            && is_array($current)
            && is_array($incoming)
        ) {
            return self::mergeTree($current, $incoming, $path, $multiFile);
        }

        $rule = self::pathRule($path);
        if ($multiFile) {
            if (in_array($dotted, ['ports', 'volumes', 'configs', 'secrets'], true)) {
                $rule = 'keyed';
            } elseif (isset(self::EXTENDS_SEQUENCES[$dotted]) || isset(self::EXTENDS_LIST_SEQUENCES[$dotted])) {
                $rule = 'list_sequence';
            }
        }

        if ($rule === 'mapping') {
            if (is_array($current) && is_array($incoming)) {
                return self::mergeTree($current, $incoming, $path, $multiFile);
            }
            return self::normalizeTags($incoming);
        }

        if ($rule === 'mapping_like') {
            return self::mergeMappingLike($current, $incoming, end($path));
        }

        if ($rule === 'container') {
            if (is_array($current) && is_array($incoming)) {
                return self::mergeTree($current, $incoming, $path, $multiFile);
            }
            return self::normalizeTags($incoming);
        }

        $incoming = self::normalizeTags($incoming);
        if ($rule === 'sequence') {
            if (self::isList($current) && self::isList($incoming)) {
                return self::dedupe([...$current, ...$incoming]);
            }
            return $incoming;
        }

        if ($rule === 'list_sequence') {
            if (self::isList($current) && self::isList($incoming)) {
                return [...$current, ...$incoming];
            }
            return $incoming;
        }

        if ($rule === 'keyed') {
            if (self::isList($current) && self::isList($incoming)) {
                return self::mergeKeyedList($current, $incoming, $dotted);
            }
            return $incoming;
        }

        return $incoming;
    }

    private static function mergeLogging(mixed $base, mixed $override): mixed
    {
        $base = self::normalizeTags($base);
        $override = self::normalizeTags($override);
        if (!is_array($base) || !is_array($override)) {
            return $override;
        }

        if (
            array_key_exists('driver', $base)
            && array_key_exists('driver', $override)
            && ($base['driver'] ?? null) !== ($override['driver'] ?? null)
        ) {
            return $override;
        }

        $result = $base;
        foreach ($override as $key => $value) {
            if ($key === 'options') {
                if ($value === null) {
                    continue;
                }
                if (is_array($result[$key] ?? null) && is_array($value)) {
                    $options = $result[$key];
                    foreach ($value as $optionKey => $optionValue) {
                        $options[$optionKey] = $optionValue;
                    }
                    $result[$key] = $options;
                } else {
                    $result[$key] = $value;
                }
            } else {
                $result[$key] = $value;
            }
        }
        return $result;
    }

    /**
     * @param list<string> $path
     */
    private static function pathRule(array $path): string
    {
        $dotted = implode('.', $path);
        if (isset(self::EXTENDS_KEYED_LISTS[$dotted])) {
            return 'keyed';
        }
        if (isset(self::EXTENDS_SEQUENCES[$dotted])) {
            return 'sequence';
        }
        if (isset(self::EXTENDS_LIST_SEQUENCES[$dotted])) {
            return 'list_sequence';
        }
        if (isset(self::EXTENDS_MAPPING_LIKES[$dotted])) {
            return 'mapping_like';
        }
        if (isset(self::EXTENDS_MAPPINGS[$dotted])) {
            return 'mapping';
        }
        if (isset(self::EXTENDS_CONTAINERS[$dotted])) {
            return 'container';
        }
        return 'replace';
    }

    private static function mergeMappingLike(mixed $base, mixed $override, string $key): mixed
    {
        if ($key === 'extra_hosts') {
            return self::mergeExtraHosts($base, $override);
        }
        if ($key === 'depends_on') {
            $result = self::dependsValues(self::normalizeTags($base));
            foreach (self::dependsValues(self::normalizeTags($override)) as $name => $value) {
                $result[$name] = $value;
            }
            return $result;
        }

        $result = self::mappingValues(self::normalizeTags($base), $key);
        if (is_array($override) && !self::isList($override)) {
            foreach ($override as $itemKey => $itemValue) {
                $name = (string) $itemKey;
                if (self::isReset($itemValue)) {
                    unset($result[$name]);
                } elseif (self::isOverride($itemValue)) {
                    $result[$name] = self::normalizeTags(self::tagValue($itemValue));
                } else {
                    $result[$name] = self::normalizeTags($itemValue);
                }
            }
        } else {
            foreach (self::mappingValues(self::normalizeTags($override), $key) as $name => $value) {
                $result[$name] = $value;
            }
        }
        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private static function dependsValues(mixed $value): array
    {
        if (is_array($value) && !self::isList($value)) {
            $result = [];
            foreach ($value as $name => $item) {
                $result[(string) $name] = $item;
            }
            return $result;
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $name) {
                $result[(string) $name] = ['condition' => 'service_started'];
            }
            return $result;
        }
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function mappingValues(mixed $value, string $key): array
    {
        if (is_array($value) && !self::isList($value)) {
            $result = [];
            foreach ($value as $itemKey => $itemValue) {
                $result[(string) $itemKey] = $itemValue;
            }
            return $result;
        }
        if (!is_array($value) || !self::isList($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                continue;
            }
            $position = strpos($item, '=');
            $name = trim($position === false ? $item : substr($item, 0, $position));
            if ($key === 'environment') {
                $result[$name] = $position === false ? null : substr($item, $position + 1);
            } else {
                $result[$name] = $position === false ? '' : substr($item, $position + 1);
            }
        }
        return $result;
    }

    /**
     * @return list<string>
     */
    private static function appendExtraHosts(mixed $base, mixed $override): array
    {
        return [...self::extraHostItems($base), ...self::extraHostItems($override)];
    }

    /**
     * @return list<string>
     */
    private static function extraHostItems(mixed $value): array
    {
        $value = self::normalizeTags($value);
        if (is_array($value) && !self::isList($value)) {
            $result = [];
            foreach ($value as $host => $ip) {
                $result[] = $host . ':' . $ip;
            }
            return $result;
        }
        if (is_array($value) && self::isList($value)) {
            return array_map(static fn (mixed $item): string => (string) $item, $value);
        }
        return [];
    }

    /**
     * @return list<string>
     */
    private static function mergeExtraHosts(mixed $base, mixed $override): array
    {
        $result = self::extraHostValues(self::normalizeTags($base));
        if (is_array($override) && !self::isList($override)) {
            foreach ($override as $host => $ip) {
                $name = (string) $host;
                if (self::isReset($ip)) {
                    unset($result[$name]);
                } elseif (self::isOverride($ip)) {
                    $result[$name] = (string) self::normalizeTags(self::tagValue($ip));
                } else {
                    $result[$name] = $ip === null ? '' : (string) self::normalizeTags($ip);
                }
            }
        } else {
            foreach (self::extraHostValues(self::normalizeTags($override)) as $host => $ip) {
                $result[$host] = $ip;
            }
        }

        $items = [];
        foreach ($result as $host => $ip) {
            $items[] = $host . ':' . $ip;
        }
        return $items;
    }

    /**
     * @return array<string, string>
     */
    private static function extraHostValues(mixed $value): array
    {
        if (is_array($value) && !self::isList($value)) {
            $result = [];
            foreach ($value as $host => $ip) {
                $result[(string) $host] = $ip === null ? '' : (string) $ip;
            }
            return $result;
        }
        if (!is_array($value) || !self::isList($value)) {
            return [];
        }
        $result = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                continue;
            }
            $position = strpos($item, ':');
            if ($position === false) {
                $result[trim($item)] = '';
            } else {
                $result[trim(substr($item, 0, $position))] = trim(substr($item, $position + 1));
            }
        }
        return $result;
    }

    /**
     * @param list<mixed> $base
     * @param list<mixed> $override
     * @return list<mixed>
     */
    private static function mergeKeyedList(array $base, array $override, string $kind): array
    {
        $result = $base;
        $positions = [];
        foreach ($result as $index => $item) {
            $key = self::itemKey($item, $kind);
            if ($key !== null) {
                $positions[$key] = $index;
            }
        }

        foreach ($override as $item) {
            $key = self::itemKey($item, $kind);
            if ($key !== null && array_key_exists($key, $positions)) {
                $result[$positions[$key]] = $item;
            } else {
                $result[] = $item;
                if ($key !== null) {
                    $positions[$key] = count($result) - 1;
                }
            }
        }
        return $result;
    }

    private static function itemKey(mixed $item, string $kind): ?string
    {
        if ($kind === 'ports') {
            return self::portKey($item);
        }
        if ($kind === 'configs' || $kind === 'secrets') {
            return self::referenceTarget($item, $kind);
        }
        if (str_starts_with($kind, 'blkio_config.')) {
            return self::blkioKey($item);
        }
        return self::mountTarget($item);
    }

    private static function mountTarget(mixed $item): ?string
    {
        if (is_string($item)) {
            $parts = explode(':', $item);
            return count($parts) > 1 ? $parts[1] : $parts[0];
        }
        if (is_array($item) && is_string($item['target'] ?? null)) {
            return $item['target'];
        }
        return null;
    }

    private static function referenceTarget(mixed $item, string $kind): ?string
    {
        if (is_string($item)) {
            $source = $item;
            $target = null;
        } elseif (is_array($item)) {
            $source = $item['source'] ?? ($item['name'] ?? null);
            $target = $item['target'] ?? null;
        } else {
            return null;
        }

        if (is_string($target) && $target !== '') {
            return $target;
        }
        if (is_string($source) && $source !== '') {
            $prefix = $kind === 'secrets' ? '/run/secrets/' : '/';
            return $prefix . $source;
        }
        return null;
    }

    private static function portKey(mixed $item): ?string
    {
        if (is_array($item)) {
            $ip = (string) ($item['host_ip'] ?? '');
            $target = (string) ($item['target'] ?? '');
            $published = (string) ($item['published'] ?? '');
            $protocol = strtolower((string) (($item['protocol'] ?? 'tcp') ?: 'tcp'));
            return "{$ip}|{$published}|{$target}|{$protocol}";
        }

        if (!is_string($item)) {
            return null;
        }

        $spec = $item;
        $protocol = 'tcp';
        if (str_contains($spec, '/')) {
            [$spec, $protocol] = explode('/', $spec);
            $protocol = preg_replace('/\/.*$/', '', $protocol) ?? $protocol;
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

    private static function blkioKey(mixed $item): ?string
    {
        if (is_array($item) && is_string($item['path'] ?? null)) {
            return $item['path'];
        }
        if (is_string($item)) {
            return explode(':', $item, 2)[0];
        }
        return null;
    }

    /**
     * @param list<mixed> $items
     * @return list<mixed>
     */
    private static function dedupe(array $items): array
    {
        $result = [];
        foreach ($items as $item) {
            if (!in_array($item, $result, true)) {
                $result[] = $item;
            }
        }
        return $result;
    }

    // Symfony's TaggedValue exposes "!reset" as the tag name "reset".
    // The compose files themselves keep the required "!" syntax.
    private static function isReset(mixed $value): bool
    {
        return $value instanceof TaggedValue && ltrim($value->getTag(), '!') === 'reset';
    }

    private static function isOverride(mixed $value): bool
    {
        return $value instanceof TaggedValue && ltrim($value->getTag(), '!') === 'override';
    }

    private static function tagValue(mixed $value): mixed
    {
        return $value instanceof TaggedValue ? $value->getValue() : $value;
    }

    private static function normalizeTags(mixed $value): mixed
    {
        if ($value instanceof TaggedValue) {
            if (self::isReset($value)) {
                return MergeReset::instance();
            }
            return self::normalizeTags($value->getValue());
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $normalized = self::normalizeTags($item);
                if (!$normalized instanceof MergeReset) {
                    $result[$key] = $normalized;
                }
            }
            return $result;
        }
        return $value;
    }

    /**
     * @param array<string, string> $env
     */
    public static function interpolate(mixed $value, array $env): mixed
    {
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[$key] = self::interpolate($item, $env);
            }
            return $result;
        }
        if (is_string($value)) {
            return self::interpolateString($value, $env);
        }
        return $value;
    }

    /**
     * @param array<string, string> $env
     */
    public static function interpolateString(string $text, array $env): string
    {
        $result = '';
        $index = 0;
        $length = strlen($text);

        while ($index < $length) {
            $char = $text[$index];
            if ($char !== '$') {
                $result .= $char;
                $index++;
                continue;
            }

            if ($index + 1 < $length && $text[$index + 1] === '$') {
                $result .= '$';
                $index += 2;
                continue;
            }

            if ($index + 1 < $length && $text[$index + 1] === '{') {
                $end = self::closingBrace($text, $index + 2);
                if ($end === -1) {
                    $result .= $char;
                    $index++;
                    continue;
                }
                $result .= self::interpolateBraced(substr($text, $index + 2, $end - $index - 2), $env);
                $index = $end + 1;
                continue;
            }

            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*/', substr($text, $index + 1), $match) === 1) {
                $name = $match[0];
                $result .= $env[$name] ?? '';
                $index += 1 + strlen($name);
                continue;
            }

            $result .= $char;
            $index++;
        }

        return $result;
    }

    private static function loadYamlText(string $text, string $path): array
    {
        try {
            $document = Yaml::parse($text, Yaml::PARSE_CUSTOM_TAGS);
        } catch (ParseException $exception) {
            throw new ComposeModelError(
                "cannot parse {$path}: {$exception->getMessage()}; fix the compose YAML"
            );
        }

        if ($document === null) {
            return [];
        }
        if (!is_array($document)) {
            throw new ComposeModelError(
                "{$path} does not contain a compose mapping; make sure it is a compose YAML file"
            );
        }
        self::validateTags($document, $path);
        return $document;
    }

    private static function validateTags(mixed $value, string $path): void
    {
        if ($value instanceof TaggedValue) {
            if (!in_array($value->getTag(), ['reset', 'override', '!reset', '!override'], true)) {
                throw new ComposeModelError(
                    "cannot parse {$path}: unsupported YAML tag '!{$value->getTag()}'"
                );
            }
            self::validateTags($value->getValue(), $path);
            return;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                self::validateTags($item, $path);
            }
        }
    }

    private static function closingBrace(string $text, int $start): int
    {
        $depth = 1;
        $index = $start;
        $length = strlen($text);
        while ($index < $length) {
            if ($text[$index] === '$' && $index + 1 < $length) {
                if ($text[$index + 1] === '{') {
                    $depth++;
                    $index += 2;
                    continue;
                }
                if ($text[$index + 1] === '$') {
                    $index += 2;
                    continue;
                }
            }
            if ($text[$index] === '}') {
                $depth--;
                if ($depth === 0) {
                    return $index;
                }
            }
            $index++;
        }
        return -1;
    }

    /**
     * @param array<string, string> $env
     */
    private static function interpolateBraced(string $content, array $env): string
    {
        if (preg_match(
            '/^([A-Za-z_][A-Za-z0-9_]*)(?:(:-|-|:\?|\?|:\+|\+)(.*))?$/s',
            $content,
            $match
        ) !== 1) {
            throw new ComposeModelError("invalid interpolation format: \${$content}");
        }

        $name = $match[1];
        $operator = $match[2] ?? null;
        $operand = $match[3] ?? '';
        $value = $env[$name] ?? null;

        if ($operator === null || $operator === '') {
            return $value ?? '';
        }

        if ($operator === ':-') {
            return ($value === null || $value === '') ? self::interpolateString($operand, $env) : $value;
        }
        if ($operator === '-') {
            return $value === null ? self::interpolateString($operand, $env) : $value;
        }
        if ($operator === ':?') {
            if ($value === null || $value === '') {
                throw new ComposeModelError(self::requiredMessage($name, $operand));
            }
            return $value;
        }
        if ($operator === '?') {
            if ($value === null) {
                throw new ComposeModelError(self::requiredMessage($name, $operand));
            }
            return $value;
        }
        if ($operator === ':+') {
            return ($value !== null && $value !== '') ? self::interpolateString($operand, $env) : '';
        }
        if ($operator === '+') {
            return $value !== null ? self::interpolateString($operand, $env) : '';
        }

        return '';
    }

    private static function requiredMessage(string $name, string $detail): string
    {
        if ($detail !== '') {
            return "required variable {$name} is missing a value: {$detail}";
        }
        return "required variable {$name} is missing a value";
    }

    private static function isList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value);
    }

    private static function isMap(mixed $value): bool
    {
        return is_array($value) && (array_is_list($value) === false || $value === []);
    }
}
