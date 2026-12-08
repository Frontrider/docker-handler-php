<?php

declare(strict_types=1);

namespace DockerHandler\Secrets;

use DockerHandler\Exception\ProjectError;
use DockerHandler\Exception\SecretError;
use DockerHandler\Project\Project;
use DockerHandler\Project\ProjectResolver;
use DockerHandler\Util\Paths;

final class SecretManager
{
    /** @var array<string, string> */
    private const DIRS = ['secret' => 'secrets', 'config' => 'configs'];

    /** @var array<string, string> */
    private const MAPS = ['secret' => 'secrets.json', 'config' => 'configs.json'];

    public static function prepareSecretFiles(
        Project $project,
        string $dataDir,
        bool $write = true
    ): SecretPlan {
        $document = self::loadCompose($project);
        $services = $document['services'] ?? null;
        if (!is_array($services) || $services === []) {
            return new SecretPlan($dataDir);
        }

        $top = [];
        foreach (['secret' => 'secrets', 'config' => 'configs'] as $kind => $key) {
            $value = $document[$key] ?? [];
            if (!is_array($value) || ($value !== [] && array_is_list($value))) {
                throw new SecretError(
                    "{$project->composeFile}: top-level '{$key}' must be a mapping; fix the compose file, then run up again"
                );
            }
            $top[$kind] = $value;
        }

        $warnings = [];
        $refs = self::collectReferences($services, $warnings);
        if ($refs === []) {
            return new SecretPlan($dataDir, [], $warnings);
        }

        $projectKey = $project->projectName
            ?? ProjectResolver::normalizeProjectName(basename($project->directory));
        $stores = [
            'secret' => FileStore::load($dataDir, self::MAPS['secret'], 'secrets'),
            'config' => FileStore::load($dataDir, self::MAPS['config'], 'configs'),
        ];

        $mappings = [];
        $targets = [];

        foreach ($refs as $kind => $entries) {
            foreach ($entries as $key => $info) {
                $key = (string) $key;
                $definition = $top[$kind][$key] ?? [];
                if (!is_array($definition)) {
                    $warnings[] = "{$kind} '{$key}': definition is not a mapping; treating it as an external file";
                    $definition = [];
                }

                if ($kind === 'secret' && array_key_exists('environment', $definition) && !array_key_exists('file', $definition)) {
                    continue;
                }

                if (str_contains($key, '$')) {
                    $warnings[] = "{$kind} '{$key}': interpolation is not supported by compose-overlay; leaving it to udocker";
                    continue;
                }

                self::validateKey($key, $project->composeFile, $kind);

                $source = self::fileSource($definition, $kind, $key, $project, $warnings);
                if ($source === null) {
                    continue;
                }

                if (!file_exists($source) && !Paths::isRelativeTo($source, $project->directory)) {
                    throw new SecretError(
                        "{$kind} '{$key}': source {$source} is outside the project and does not exist; create it before running compose-overlay, then run up again"
                    );
                }

                $mapKey = self::mapKey($projectKey, $key, $definition, $kind, $warnings);
                $store = $stores[$kind];
                $default = $dataDir . '/' . self::DIRS[$kind] . '/' . self::safeName($projectKey) . '/' . self::safeName($key);

                $managed = $store->get($mapKey);
                if ($managed === null) {
                    if (file_exists($source) && is_link($source)) {
                        $warnings[] = "{$kind} '{$key}': source {$source} is a symlink; leaving it unmanaged";
                        continue;
                    }
                    if (file_exists($source) && is_file($source)) {
                        $managed = $source;
                        $store->put($mapKey, $source);
                    } elseif (file_exists($default) && is_file($default)) {
                        $managed = $default;
                        $store->put($mapKey, $default);
                    } else {
                        throw new SecretError(
                            "{$kind} '{$key}' has no file; put one at {$default} or add \"{$mapKey}\": \"/path/to/file\" to {$store->path()}, then run up again"
                        );
                    }
                }

                $managed = Paths::resolve($managed);
                if (!is_file($managed)) {
                    throw new SecretError(
                        "{$kind} '{$key}' maps to {$managed}, which is not an existing file; create it or change the entry in {$store->path()}, then run up again"
                    );
                }

                if (is_link($source) && !file_exists($source)) {
                    throw new SecretError(
                        "{$kind} '{$key}': source {$source} is a broken symlink; remove it or point it at {$managed}, then run up again"
                    );
                }
                if (file_exists($source)) {
                    if (!is_file($source)) {
                        throw new SecretError(
                            "{$kind} '{$key}': source {$source} is not a file; replace it with a file, then run up again"
                        );
                    }
                    if (Paths::resolve($source) !== $managed) {
                        throw new SecretError(
                            "{$kind} '{$key}' exists at both {$source} and {$managed}; move or remove one of them, then run up again"
                        );
                    }
                }

                if ($info['uid'] || $info['gid']) {
                    $warnings[] = "{$kind} '{$key}': uid/gid are not supported by udocker; the file keeps its host ownership";
                }
                $mode = self::resolveMode(
                    $kind,
                    $key,
                    $info['modes'],
                    $source,
                    $managed,
                    $project,
                    $dataDir,
                    $warnings
                );

                $mappings["{$kind} {$mapKey}"] = $managed;
                $targets[] = [
                    'kind' => $kind,
                    'key' => $key,
                    'mapKey' => $mapKey,
                    'source' => $source,
                    'managed' => $managed,
                    'mode' => $mode,
                ];
            }
        }

        if ($write) {
            foreach ($stores as $store) {
                $store->save();
            }
            foreach ($targets as $target) {
                self::prepareTarget($target);
            }
        }

        return new SecretPlan($dataDir, $mappings, $warnings);
    }

    /**
     * @param array{kind: string, key: string, mapKey: string, source: string, managed: string, mode: ?int} $target
     */
    private static function prepareTarget(array $target): void
    {
        if (!file_exists($target['source']) && !is_link($target['source'])) {
            self::ensureDir(dirname($target['source']));
            self::symlinkFile($target['managed'], $target['source'], $target);
        }
        if ($target['mode'] !== null) {
            self::chmod($target['managed'], $target['mode'], $target);
        }
    }

    /**
     * @param list<mixed> $modes
     * @param list<string> $warnings
     */
    private static function resolveMode(
        string $kind,
        string $key,
        array $modes,
        string $source,
        string $managed,
        Project $project,
        string $dataDir,
        array &$warnings
    ): ?int {
        $parsed = [];
        foreach ($modes as $raw) {
            $mode = self::parseMode($raw);
            if ($mode === null) {
                $warnings[] = "{$kind} '{$key}': invalid mode " . var_export($raw, true) . '; ignoring it';
                continue;
            }
            $parsed[] = $mode;
        }

        if ($parsed !== []) {
            $explicit = true;
            $distinct = array_values(array_unique($parsed));
            sort($distinct, SORT_NUMERIC);
            if (count($distinct) > 1) {
                $warnings[] = "{$kind} '{$key}': multiple modes are used; applying " . sprintf('%04o', $distinct[0]);
            }
            $mode = $distinct[0];
        } elseif ($managed !== $source) {
            $explicit = false;
            $mode = 0444;
        } else {
            return null;
        }

        $insideProject = Paths::isRelativeTo($managed, $project->directory);
        $insideData = Paths::isRelativeTo($managed, $dataDir);
        if (!$insideProject && !$insideData) {
            if ($explicit) {
                $warnings[] = "{$kind} '{$key}': mode " . sprintf('%04o', $mode) . " was not applied to {$managed}; the file is outside the project and data folder";
            }
            return null;
        }
        return $mode;
    }

    /**
     * @param array<string, mixed> $services
     * @param list<string> $warnings
     * @return array<string, array<string, array{modes: list<mixed>, uid: bool, gid: bool}>>
     */
    private static function collectReferences(array $services, array &$warnings): array
    {
        $refs = [];
        foreach ($services as $serviceName => $service) {
            if (!is_array($service)) {
                continue;
            }
            foreach (['secret' => 'secrets', 'config' => 'configs'] as $kind => $section) {
                $items = $service[$section] ?? null;
                if ($items === null) {
                    continue;
                }
                if (!is_array($items) || !array_is_list($items)) {
                    $warnings[] = "service '{$serviceName}': {$section} must be a list; skipping it";
                    continue;
                }
                foreach ($items as $item) {
                    if (is_string($item)) {
                        $key = $item;
                        $mode = null;
                        $uid = null;
                        $gid = null;
                    } elseif (is_array($item)) {
                        $key = $item['source'] ?? ($item['name'] ?? null);
                        $mode = $item['mode'] ?? null;
                        $uid = $item['uid'] ?? null;
                        $gid = $item['gid'] ?? null;
                    } else {
                        $warnings[] = "service '{$serviceName}': invalid {$section} entry; skipping it";
                        continue;
                    }
                    if (!is_string($key) || $key === '') {
                        $warnings[] = "service '{$serviceName}': {$section} entry has no source name; skipping it";
                        continue;
                    }
                    if (!isset($refs[$kind][$key])) {
                        $refs[$kind][$key] = ['modes' => [], 'uid' => false, 'gid' => false];
                    }
                    if ($mode !== null) {
                        $refs[$kind][$key]['modes'][] = $mode;
                    }
                    if ($uid !== null) {
                        $refs[$kind][$key]['uid'] = true;
                    }
                    if ($gid !== null) {
                        $refs[$kind][$key]['gid'] = true;
                    }
                }
            }
        }
        return $refs;
    }

    /**
     * @param array<string, mixed> $definition
     * @param list<string> $warnings
     */
    private static function fileSource(
        mixed $definition,
        string $kind,
        string $key,
        Project $project,
        array &$warnings
    ): ?string {
        if (is_array($definition)) {
            $fileValue = $definition['file'] ?? null;
            if (is_string($fileValue) && trim($fileValue) !== '') {
                if (str_contains($fileValue, '$')) {
                    $warnings[] = "{$kind} '{$key}': file path uses interpolation; leaving it to udocker";
                    return null;
                }
                $path = Paths::expandUser(trim($fileValue));
                if (!Paths::isAbsolute($path)) {
                    $path = $project->directory . '/' . $path;
                }
                return Paths::resolve($path);
            }
        }
        return Paths::resolve($project->directory . '/' . self::DIRS[$kind] . '/' . $key);
    }

    /**
     * @param array<string, mixed> $definition
     * @param list<string> $warnings
     */
    private static function mapKey(
        string $projectKey,
        string $key,
        mixed $definition,
        string $kind,
        array &$warnings
    ): string {
        if (is_array($definition)) {
            $name = $definition['name'] ?? null;
            if (is_string($name) && trim($name) !== '') {
                if (!str_contains($name, '$')) {
                    return trim($name);
                }
                $warnings[] = "{$kind} '{$key}': name '{$name}' uses interpolation; using {$projectKey}_{$key} as its mapping key";
            }
        }
        return $projectKey . '_' . $key;
    }

    private static function validateKey(string $key, string $composeFile, string $kind): void
    {
        if ($key === '' || $key === '.' || $key === '..' || str_contains($key, '/') || str_contains($key, "\0")) {
            throw new SecretError(
                "{$composeFile}: invalid {$kind} name '{$key}'; use a name without path separators or '..', then run up again"
            );
        }
    }

    private static function parseMode(mixed $value): ?int
    {
        if (is_bool($value)) {
            return null;
        }
        if (is_int($value)) {
            return ($value >= 0 && $value <= 0777) ? $value : null;
        }
        if (is_string($value)) {
            $text = strtolower(trim($value));
            if (str_starts_with($text, '0o')) {
                $text = substr($text, 2);
            }
            if (preg_match('/^[+-]?[0-7]+$/', $text) !== 1) {
                return null;
            }
            $sign = 1;
            if (str_starts_with($text, '-')) {
                $sign = -1;
                $text = substr($text, 1);
            } elseif (str_starts_with($text, '+')) {
                $text = substr($text, 1);
            }
            $mode = $sign * (int) octdec($text);
            return ($mode >= 0 && $mode <= 0777) ? $mode : null;
        }
        return null;
    }

    private static function ensureDir(string $path): void
    {
        if (file_exists($path) && !is_dir($path)) {
            throw new SecretError(
                "compose-overlay expected a directory at {$path}, but a file is there; remove or rename it, then run up again"
            );
        }
        try {
            Paths::ensureDirectory($path);
        } catch (\RuntimeException $error) {
            throw new SecretError(
                "compose-overlay could not create {$path}; check permissions, then run up again",
                0,
                $error
            );
        }
    }

    /**
     * @param array{kind: string, key: string, mapKey: string, source: string, managed: string, mode: ?int} $target
     */
    private static function symlinkFile(string $managed, string $source, array $target): void
    {
        if (file_exists($source) || is_link($source)) {
            throw new SecretError(
                "compose-overlay could not prepare {$target['kind']} '{$target['key']}': {$source} already exists; remove or rename it, then run up again"
            );
        }
        if (!@symlink($managed, $source)) {
            throw new SecretError(
                "compose-overlay could not link {$target['kind']} '{$target['key']}' to {$managed}; check permissions and symlink support, then run up again"
            );
        }
    }

    /**
     * @param array{kind: string, key: string, mapKey: string, source: string, managed: string, mode: ?int} $target
     */
    private static function chmod(string $path, int $mode, array $target): void
    {
        if (!@chmod($path, $mode)) {
            throw new SecretError(
                "compose-overlay could not set mode " . sprintf('%04o', $mode) . " on {$path} for {$target['kind']} '{$target['key']}'; check permissions, then run up again"
            );
        }
    }

    private static function safeName(string $name): string
    {
        $safe = trim(preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?? '', '._');
        if ($safe !== $name) {
            $digest = substr(sha1($name), 0, 8);
            $safe = ($safe !== '' ? $safe : 'file') . '-' . $digest;
        }
        return $safe !== '' ? $safe : 'file';
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadCompose(Project $project): array
    {
        try {
            return ProjectResolver::loadComposeDocument($project);
        } catch (ProjectError $error) {
            throw new SecretError($error->getMessage(), 0, $error);
        }
    }
}
