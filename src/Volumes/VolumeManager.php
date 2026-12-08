<?php

declare(strict_types=1);

namespace DockerHandler\Volumes;

use DockerHandler\Exception\ProjectError;
use DockerHandler\Exception\VolumeError;
use DockerHandler\Project\Project;
use DockerHandler\Project\ProjectResolver;
use DockerHandler\Util\Paths;

final class VolumeManager
{
    public const STATE_DIR = '.udocker-compose';
    public const VOLUMES_DIR = 'volumes';

    public static function prepareVolumeLinks(
        Project $project,
        string $dataDir,
        bool $write = true
    ): VolumePlan {
        $document = self::loadCompose($project);
        $declared = $document['volumes'] ?? null;
        if ($declared === null) {
            return new VolumePlan($dataDir);
        }
        if (!is_array($declared) || ($declared !== [] && array_is_list($declared))) {
            throw new VolumeError(
                "{$project->composeFile}: top-level 'volumes' must be a mapping; fix the compose file, then run up again"
            );
        }
        if ($declared === []) {
            return new VolumePlan($dataDir);
        }

        $projectKey = $project->projectName
            ?? ProjectResolver::normalizeProjectName(basename($project->directory));
        $managedRoot = Paths::resolve($dataDir . '/' . self::VOLUMES_DIR);
        $projectRoot = Paths::resolve($managedRoot . '/' . self::safeComponent($projectKey));
        $linkDir = $project->directory . '/' . self::STATE_DIR . '/' . self::VOLUMES_DIR;

        if (Paths::isRelativeToLexical($projectRoot, $linkDir)) {
            throw new VolumeError(
                "the data folder {$dataDir} is inside the project's udocker state folder; choose another --data folder or APP_MANAGER_DATA"
            );
        }

        $store = VolumeStore::load($dataDir);
        $warnings = [];
        $mappings = [];
        $slots = [];

        foreach ($declared as $key => $config) {
            if (!is_string($key)) {
                throw new VolumeError(
                    "volume names must be strings in {$project->composeFile}; quote the name, then run up again"
                );
            }
            if (str_contains($key, '$')) {
                $warnings[] = "volume '{$key}': interpolation is not supported by compose-overlay; use a literal volume name in {$project->composeFile} (it is currently left to udocker)";
                continue;
            }

            self::validateVolumeKey($key, $project->composeFile);
            $slot = $projectRoot . '/' . $key;

            $external = self::externalName($key, $config, $project->composeFile);
            if ($external !== null) {
                $path = $store->get($external);
                if ($path === null) {
                    throw new VolumeError(
                        "external volume '{$external}' has no entry in the volume map at {$store->dataDir}/" . VolumeStore::MAPPING_FILENAME . "; create or edit that file and add \"{$external}\": \"/path/to/existing/directory\" inside its \"volumes\" object, then run up again"
                    );
                }
                if (!is_dir($path)) {
                    throw new VolumeError(
                        "external volume '{$external}' maps to {$path}, which is not an existing directory; create that directory or change the entry in the volume map, then run up again"
                    );
                }
                if (Paths::isRelativeTo($path, $managedRoot)) {
                    throw new VolumeError(
                        "external volume '{$external}' must map outside compose-overlay's managed volume folder ({$managedRoot}); choose another directory in the volume map, then run up again"
                    );
                }
                $mappings[$external] = $path;
                $slots[] = ['name' => $external, 'slot' => $slot, 'path' => $path, 'kind' => 'external'];
                continue;
            }

            $tmpfs = self::isLocalTmpfs($config);
            $bindPath = $tmpfs ? null : self::localBindPath($config, $project);
            $tmpfsDefault = $tmpfs
                ? Paths::resolve(self::tmpfsRoot() . '/' . self::safeComponent($projectKey) . '/' . self::safeComponent($key))
                : null;

            if (!$tmpfs && $bindPath === null) {
                $driverWarning = self::driverWarning($key, $config);
                if ($driverWarning !== null) {
                    $warnings[] = $driverWarning;
                }
            } elseif ($bindPath !== null && self::bindReadOnly($config)) {
                $warnings[] = "volume '{$key}': read-only is not supported for local bind volumes by udocker; the directory will be writable";
            }

            $mapKey = self::mappingKey($projectKey, $key, $config, $warnings);
            $path = $store->get($mapKey);
            if ($path === null) {
                if ($bindPath !== null) {
                    $path = $bindPath;
                } elseif ($tmpfsDefault !== null) {
                    $path = $tmpfsDefault;
                } else {
                    $path = $slot;
                }
                $store->put($mapKey, $path);
            } elseif ($bindPath !== null && $path !== $bindPath) {
                $warnings[] = "volume '{$mapKey}': using the mapped directory {$path}; the compose driver path {$bindPath} is ignored";
            }

            if ($tmpfs && $path === $tmpfsDefault) {
                $warnings[] = "volume '{$mapKey}': tmpfs is emulated with {$path}; size limits and mount options are not enforced";
            }

            $kind = $path === $slot ? 'default' : 'local';
            $mappings[$mapKey] = $path;
            $slots[] = ['name' => $mapKey, 'slot' => $slot, 'path' => $path, 'kind' => $kind];
        }

        if ($slots === []) {
            return new VolumePlan($dataDir, [], $warnings);
        }

        if ($write) {
            self::ensureDir(dirname($projectRoot));
            self::ensureVolumeRoot($linkDir, $projectRoot, $warnings);
            foreach ($slots as $prepared) {
                if ($prepared['kind'] === 'default') {
                    self::ensureDefaultSlot($prepared, $warnings);
                } elseif ($prepared['kind'] === 'external') {
                    self::ensureExternalSlot($prepared, $warnings);
                } else {
                    self::ensureOverrideSlot($prepared, $warnings);
                }
            }
            $store->save();
        }

        return new VolumePlan($dataDir, $mappings, $warnings);
    }

    /**
     * @return list<string>
     */
    public static function cleanupTmpfsVolumes(Project $project, string $dataDir): array
    {
        $document = self::loadCompose($project);
        $declared = $document['volumes'] ?? null;
        if (!is_array($declared) || $declared === []) {
            return [];
        }

        $projectKey = $project->projectName
            ?? ProjectResolver::normalizeProjectName(basename($project->directory));
        $projectRoot = Paths::resolve($dataDir . '/' . self::VOLUMES_DIR . '/' . self::safeComponent($projectKey));
        $tmpfsRoot = self::tmpfsRoot();
        $store = VolumeStore::load($dataDir);
        $warnings = [];
        $removed = false;

        foreach ($declared as $key => $config) {
            if (!is_string($key) || str_contains($key, '$') || !self::isLocalTmpfs($config)) {
                continue;
            }
            try {
                self::validateVolumeKey($key, $project->composeFile);
            } catch (VolumeError) {
                continue;
            }

            $mapKey = self::mappingKey($projectKey, $key, $config, $warnings);
            $path = $store->get($mapKey);
            if ($path === null) {
                $path = Paths::resolve($tmpfsRoot . '/' . self::safeComponent($projectKey) . '/' . self::safeComponent($key));
            }

            $slot = $projectRoot . '/' . $key;
            if (is_link($slot) && !@unlink($slot)) {
                $warnings[] = "could not unlink tmpfs volume link {$slot}";
            }

            if (Paths::isRelativeTo($path, $tmpfsRoot) && $path !== $tmpfsRoot) {
                if (is_dir($path)) {
                    try {
                        self::removeRecursive($path);
                        $removed = true;
                    } catch (\Throwable $error) {
                        self::orphanTmpfsPath($store, $mapKey, $path, $error, $warnings);
                    }
                } elseif (file_exists($path) || is_link($path)) {
                    if (@unlink($path)) {
                        $removed = true;
                    } else {
                        self::orphanTmpfsPath($store, $mapKey, $path, new \RuntimeException('unlink failed'), $warnings);
                    }
                }
            } elseif (file_exists($path)) {
                $warnings[] = "tmpfs data at {$path} was not deleted because it is outside {$tmpfsRoot}";
            }
        }

        if ($store->dirty) {
            try {
                $store->save();
            } catch (VolumeError $error) {
                $warnings[] = "could not update the volume map after resetting tmpfs: {$error->getMessage()}";
            }
        }

        if ($removed) {
            @rmdir($tmpfsRoot . '/' . self::safeComponent($projectKey));
        }

        return $warnings;
    }

    /**
     * @param array{name: string, slot: string, path: string, kind: string} $prepared
     * @param list<string> $warnings
     */
    private static function orphanTmpfsPath(
        VolumeStore $store,
        string $mapKey,
        string $path,
        \Throwable $error,
        array &$warnings
    ): void {
        $orphan = dirname($path) . '/.' . basename($path) . '.stale-' . substr(bin2hex(random_bytes(4)), 0, 8);
        if (@rename($path, $orphan)) {
            $warnings[] = "could not delete tmpfs data at {$path} ({$error->getMessage()}); moved it to {$orphan} and left it for the OS";
            return;
        }

        $fresh = dirname($path) . '/' . basename($path) . '-' . substr(bin2hex(random_bytes(4)), 0, 8);
        $store->set($mapKey, $fresh);
        $warnings[] = "could not clean tmpfs data at {$path} ({$error->getMessage()}); the volume link was removed and the next start will use {$fresh}; the old directory is left for the OS";
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $warnings
     */
    private static function mappingKey(string $projectKey, string $key, mixed $config, array &$warnings): string
    {
        if (is_array($config)) {
            $explicit = $config['name'] ?? null;
            if (is_string($explicit) && trim($explicit) !== '') {
                $name = trim($explicit);
                if (!str_contains($name, '$')) {
                    return $name;
                }
                $warnings[] = "volume '{$key}': name '{$name}' uses interpolation; using {$projectKey}_{$key} as its mapping key. Set a literal name to control the mapping";
            }
        }
        return $projectKey . '_' . $key;
    }

    private static function externalName(string $key, mixed $config, string $composeFile): ?string
    {
        if (!is_array($config) || empty($config['external'])) {
            return null;
        }

        $explicit = $config['name'] ?? null;
        if (is_string($explicit) && trim($explicit) !== '') {
            if (str_contains($explicit, '$')) {
                throw new VolumeError(
                    "{$composeFile}: external volume '{$key}' name '{$explicit}' uses interpolation; use a literal name in the compose file, then run up again"
                );
            }
            return trim($explicit);
        }

        $external = $config['external'];
        if (is_array($external)) {
            $legacy = $external['name'] ?? null;
            if (is_string($legacy) && trim($legacy) !== '') {
                if (str_contains($legacy, '$')) {
                    throw new VolumeError(
                        "{$composeFile}: external volume '{$key}' name '{$legacy}' uses interpolation; use a literal name in the compose file, then run up again"
                    );
                }
                return trim($legacy);
            }
        }

        return $key;
    }

    private static function driverWarning(string $key, mixed $config): ?string
    {
        if ($config === null) {
            return null;
        }
        if (!is_array($config)) {
            return "volume '{$key}': definition is not a mapping; treating it as a local volume. Fix the volume definition if that is not intended";
        }
        $driver = $config['driver'] ?? null;
        if ($driver && (string) $driver !== 'local') {
            return "volume '{$key}': driver '{$driver}' is not supported by udocker; storing it as a local directory. Use a mapping entry to choose the directory";
        }
        if (!empty($config['driver_opts'])) {
            return "volume '{$key}': driver options are not supported; storing it as a local directory. Use a mapping entry to choose the directory";
        }
        return null;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, true>
     */
    private static function bindFlags(array $options): array
    {
        $raw = $options['o'] ?? null;
        if (!is_string($raw)) {
            return [];
        }
        $flags = [];
        foreach (explode(',', $raw) as $part) {
            $part = strtolower(trim($part));
            if ($part !== '') {
                $flags[$part] = true;
            }
        }
        return $flags;
    }

    private static function tmpfsRoot(): string
    {
        return Paths::resolve(rtrim(sys_get_temp_dir(), '/') . '/compose-overlay');
    }

    private static function isLocalTmpfs(mixed $config): bool
    {
        if (!is_array($config) || !empty($config['external'])) {
            return false;
        }
        $driver = $config['driver'] ?? null;
        if ($driver && (string) $driver !== 'local') {
            return false;
        }
        $options = $config['driver_opts'] ?? null;
        if (!is_array($options)) {
            return false;
        }
        if (strtolower((string) ($options['type'] ?? '')) !== 'tmpfs') {
            return false;
        }
        $device = $options['device'] ?? null;
        if ($device !== null && !in_array(strtolower(trim((string) $device)), ['', 'tmpfs'], true)) {
            return false;
        }
        return true;
    }

    private static function localBindPath(mixed $config, Project $project): ?string
    {
        if (!is_array($config) || !empty($config['external'])) {
            return null;
        }
        $driver = $config['driver'] ?? null;
        if ($driver && (string) $driver !== 'local') {
            return null;
        }
        $options = $config['driver_opts'] ?? null;
        if (!is_array($options)) {
            return null;
        }
        $volumeType = $options['type'] ?? null;
        if ($volumeType !== null && !in_array(strtolower((string) $volumeType), ['none', 'bind'], true)) {
            return null;
        }
        $flags = self::bindFlags($options);
        if (!isset($flags['bind']) && !isset($flags['rbind'])) {
            return null;
        }
        $device = $options['device'] ?? null;
        if (!is_string($device) || trim($device) === '') {
            return null;
        }
        $path = Paths::expandUser(trim($device));
        if (!Paths::isAbsolute($path)) {
            $path = $project->directory . '/' . $path;
        }
        return Paths::resolve($path);
    }

    private static function bindReadOnly(mixed $config): bool
    {
        if (!is_array($config)) {
            return false;
        }
        $options = $config['driver_opts'] ?? null;
        if (!is_array($options)) {
            return false;
        }
        return isset(self::bindFlags($options)['ro']);
    }

    private static function validateVolumeKey(string $key, string $composeFile): void
    {
        if ($key === '' || $key === '.' || $key === '..' || str_contains($key, '/') || str_contains($key, "\0")) {
            throw new VolumeError(
                "{$composeFile}: invalid volume name '{$key}'; use a name without path separators or '..', then run up again"
            );
        }
    }

    private static function safeComponent(string $name): string
    {
        $safe = trim(preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?? '', '._');
        if ($safe !== $name) {
            $digest = substr(sha1($name), 0, 8);
            $safe = ($safe !== '' ? $safe : 'volume') . '-' . $digest;
        }
        return $safe !== '' ? $safe : 'volume';
    }

    public static function ensureDir(string $path): void
    {
        if (file_exists($path) && !is_dir($path)) {
            throw new VolumeError(
                "compose-overlay expected a directory at {$path}, but a file is there; remove or rename it, then run up again"
            );
        }
        try {
            Paths::ensureDirectory($path);
        } catch (\RuntimeException $error) {
            throw new VolumeError(
                "compose-overlay could not create {$path}; check permissions, then run up again",
                0,
                $error
            );
        }
    }

    private static function linkTarget(string $link): string
    {
        $target = (string) readlink($link);
        if (!Paths::isAbsolute($target)) {
            $target = dirname($link) . '/' . $target;
        }
        return Paths::resolve($target);
    }

    private static function isEmptyDir(string $path): bool
    {
        if (!is_dir($path)) {
            return false;
        }
        $entries = scandir($path);
        return $entries !== false && count($entries) <= 2;
    }

    private static function move(string $source, string $destination): void
    {
        if (file_exists($destination) || is_link($destination)) {
            throw new VolumeError(
                "compose-overlay could not move {$source}: {$destination} already exists; move or remove one of them, then run up again"
            );
        }
        self::ensureDir(dirname($destination));
        if (@rename($source, $destination)) {
            return;
        }
        try {
            self::copyRecursive($source, $destination);
            self::removeRecursive($source);
        } catch (\Throwable $error) {
            throw new VolumeError(
                "compose-overlay could not move {$source} to {$destination}: {$error->getMessage()}; check permissions and free space, then run up again",
                0,
                $error
            );
        }
    }

    private static function copyRecursive(string $source, string $destination): void
    {
        if (is_link($source)) {
            $target = readlink($source);
            if ($target === false || !@symlink($target, $destination)) {
                throw new \RuntimeException("cannot copy symlink {$source}");
            }
            return;
        }
        if (is_dir($source)) {
            self::ensureDir($destination);
            foreach (scandir($source) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                self::copyRecursive($source . '/' . $entry, $destination . '/' . $entry);
            }
            return;
        }
        if (!@copy($source, $destination)) {
            throw new \RuntimeException("cannot copy {$source}");
        }
    }

    private static function removeRecursive(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            if (!@unlink($path)) {
                throw new \RuntimeException("cannot remove {$path}");
            }
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::removeRecursive($path . '/' . $entry);
        }
        if (!@rmdir($path)) {
            throw new \RuntimeException("cannot remove {$path}");
        }
    }

    /**
     * @param list<string> $warnings
     */
    private static function mergeInto(string $source, string $destination, array &$warnings): void
    {
        self::ensureDir($destination);
        foreach (scandir($source) ?: [] as $child) {
            if ($child === '.' || $child === '..') {
                continue;
            }
            $sourceChild = $source . '/' . $child;
            $target = $destination . '/' . $child;
            if (!file_exists($target) && !is_link($target)) {
                self::move($sourceChild, $target);
                $warnings[] = "moved existing volume data into {$target}";
                continue;
            }
            if (is_dir($sourceChild) && is_dir($target)) {
                if (self::isEmptyDir($sourceChild)) {
                    @rmdir($sourceChild);
                    continue;
                }
                if (self::isEmptyDir($target)) {
                    @rmdir($target);
                    self::move($sourceChild, $target);
                    $warnings[] = "moved existing volume data into {$target}";
                    continue;
                }
            }
            throw new VolumeError(
                "compose-overlay found volume data in both {$source} and {$destination}; move or remove one set, then run up again"
            );
        }
        if (!@rmdir($source)) {
            throw new VolumeError(
                "compose-overlay could not remove {$source} after moving its contents; remove it yourself, then run up again"
            );
        }
    }

    /**
     * @param list<string> $warnings
     */
    private static function ensureVolumeRoot(string $link, string $root, array &$warnings): void
    {
        self::ensureDir(dirname($link));
        self::ensureDir(dirname($root));

        if (is_link($link)) {
            $current = self::linkTarget($link);
            if ($current === $root) {
                self::ensureDir($root);
                return;
            }
            if (file_exists($current)) {
                $warnings[] = "compose-overlay now stores volume data in {$root}; data at {$current} was left in place. Move it if you need it";
            }
            @unlink($link);
            self::ensureDir($root);
            self::symlink($root, $link);
            return;
        }

        if (file_exists($link)) {
            if (!is_dir($link)) {
                throw new VolumeError(
                    "compose-overlay cannot prepare the udocker volume folder because {$link} is a file; remove or rename it, then run up again"
                );
            }
            if (!file_exists($root)) {
                self::move($link, $root);
                $warnings[] = "moved existing udocker volume data into {$root}";
            } else {
                self::mergeInto($link, $root, $warnings);
            }
        } else {
            self::ensureDir($root);
        }

        self::symlink($root, $link);
    }

    private static function symlink(string $target, string $link): void
    {
        if (file_exists($link) || is_link($link)) {
            throw new VolumeError(
                "compose-overlay could not prepare {$target}: {$link} already exists; remove or rename it, then run up again"
            );
        }
        if (!@symlink($target, $link)) {
            throw new VolumeError(
                "compose-overlay could not link {$target} into the project; check permissions and symlink support, then run up again"
            );
        }
    }

    /**
     * @param array{name: string, slot: string, path: string, kind: string} $prepared
     * @param list<string> $warnings
     */
    private static function ensureDefaultSlot(array $prepared, array &$warnings): void
    {
        $slot = $prepared['path'];
        if (is_link($slot)) {
            $old = self::linkTarget($slot);
            @unlink($slot);
            $warnings[] = "volume '{$prepared['name']}' now uses {$slot}; data at {$old} was left in place. Move it if you need it";
        } elseif (file_exists($slot) && !is_dir($slot)) {
            throw new VolumeError(
                "volume '{$prepared['name']}' cannot use {$slot}: a file exists there; remove or rename that file, then run up again"
            );
        }
        self::ensureDir($slot);
    }

    /**
     * @param array{name: string, slot: string, path: string, kind: string} $prepared
     * @param list<string> $warnings
     */
    private static function ensureOverrideSlot(array $prepared, array &$warnings): void
    {
        $slot = $prepared['slot'];
        $target = $prepared['path'];
        $name = $prepared['name'];

        if ($slot === $target) {
            self::ensureDefaultSlot($prepared, $warnings);
            return;
        }
        if (Paths::isRelativeTo($slot, $target) || Paths::isRelativeTo($target, $slot)) {
            throw new VolumeError(
                "volume '{$name}' cannot map to {$target} because that would create a recursive link; choose another directory in the volume map, then run up again"
            );
        }

        if (is_link($slot)) {
            if (self::linkTarget($slot) === $target) {
                self::ensureDir($target);
                return;
            }
            $old = self::linkTarget($slot);
            @unlink($slot);
            $warnings[] = "volume '{$name}' now points at {$target}; data at {$old} was left in place. Move it if you need it";
        } elseif (file_exists($slot)) {
            if (!is_dir($slot)) {
                throw new VolumeError(
                    "volume '{$name}' cannot use {$slot}: a file exists there; remove or rename that file, then run up again"
                );
            }
            if (self::isEmptyDir($slot)) {
                @rmdir($slot);
            } elseif (!file_exists($target)) {
                self::ensureDir(dirname($target));
                self::move($slot, $target);
                $warnings[] = "moved existing data for volume '{$name}' to {$target}";
            } elseif (is_dir($target) && self::isEmptyDir($target)) {
                @rmdir($target);
                self::move($slot, $target);
                $warnings[] = "moved existing data for volume '{$name}' to {$target}";
            } else {
                throw new VolumeError(
                    "volume '{$name}' has data in both {$slot} and {$target}; move or remove one of them, then run up again"
                );
            }
        }

        self::ensureDir($target);
        self::symlink($target, $slot);
    }

    /**
     * @param array{name: string, slot: string, path: string, kind: string} $prepared
     * @param list<string> $warnings
     */
    private static function ensureExternalSlot(array $prepared, array &$warnings): void
    {
        $slot = $prepared['slot'];
        $target = $prepared['path'];
        $name = $prepared['name'];

        if (is_link($slot)) {
            if (self::linkTarget($slot) === $target) {
                return;
            }
            $old = self::linkTarget($slot);
            @unlink($slot);
            $warnings[] = "external volume '{$name}' now points at {$target}; data at {$old} was left in place. Move it if you need it";
        } elseif (file_exists($slot)) {
            if (!is_dir($slot)) {
                throw new VolumeError(
                    "external volume '{$name}' cannot use {$slot}: a file exists there; remove or rename that file, then run up again"
                );
            }
            if (!self::isEmptyDir($slot)) {
                throw new VolumeError(
                    "external volume '{$name}': volume data already exists at {$slot}; move or remove it, then run up again"
                );
            }
            @rmdir($slot);
        }

        self::symlink($target, $slot);
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadCompose(Project $project): array
    {
        try {
            return ProjectResolver::loadComposeDocument($project);
        } catch (ProjectError $error) {
            throw new VolumeError($error->getMessage(), 0, $error);
        }
    }
}
