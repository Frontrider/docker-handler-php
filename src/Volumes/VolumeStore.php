<?php

declare(strict_types=1);

namespace DockerHandler\Volumes;

use DockerHandler\Exception\VolumeError;
use DockerHandler\Util\Json;
use DockerHandler\Util\Paths;

final class VolumeStore
{
    public const MAPPING_FILENAME = 'volumes.json';
    public const MAPPING_VERSION = 1;

    /**
     * @param array<string, mixed> $document
     * @param array<string, string> $volumes
     */
    public function __construct(
        public readonly string $dataDir,
        public array $document,
        public array $volumes,
        public bool $dirty = false,
    ) {
    }

    public static function load(string $dataDir): self
    {
        $path = $dataDir . '/' . self::MAPPING_FILENAME;
        if (!file_exists($path)) {
            return new self($dataDir, [], []);
        }

        $text = @file_get_contents($path);
        if ($text === false) {
            throw new VolumeError(
                "cannot read volume map {$path}: check permissions; fix the JSON or restore the file, then run up again"
            );
        }
        try {
            $document = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new VolumeError(
                "cannot read volume map {$path}: {$error->getMessage()}; fix the JSON or restore the file, then run up again"
            );
        }
        if (!is_array($document) || ($document !== [] && array_is_list($document))) {
            throw new VolumeError(
                "volume map {$path} must contain a JSON object; fix the file, then run up again"
            );
        }

        $rawVolumes = $document['volumes'] ?? [];
        if (!is_array($rawVolumes) || ($rawVolumes !== [] && array_is_list($rawVolumes))) {
            throw new VolumeError(
                "volume map {$path}: 'volumes' must be an object; fix the file, then run up again"
            );
        }

        $volumes = [];
        foreach ($rawVolumes as $name => $value) {
            if (!is_string($name) || !is_string($value) || trim($value) === '') {
                throw new VolumeError(
                    "volume map {$path}: entry '{$name}' must map to a directory path; use a string path, then run up again"
                );
            }
            $volumes[$name] = self::mappingPath($dataDir, $value);
        }

        return new self($dataDir, $document, $volumes);
    }

    public function get(string $name): ?string
    {
        return $this->volumes[$name] ?? null;
    }

    public function put(string $name, string $path): void
    {
        if (!array_key_exists($name, $this->volumes)) {
            $this->volumes[$name] = $path;
            $this->dirty = true;
        }
    }

    public function set(string $name, string $path): void
    {
        if (($this->volumes[$name] ?? null) !== $path) {
            $this->volumes[$name] = $path;
            $this->dirty = true;
        }
    }

    public function save(): void
    {
        if (!$this->dirty) {
            return;
        }

        $document = $this->document;
        if (!array_key_exists('version', $document)) {
            $document['version'] = self::MAPPING_VERSION;
        }
        ksort($this->volumes, SORT_STRING);
        $document['volumes'] = $this->volumes;
        self::atomicWrite($this->dataDir . '/' . self::MAPPING_FILENAME, Json::encode($document) . "\n");
        $this->dirty = false;
    }

    private static function mappingPath(string $dataDir, string $value): string
    {
        $path = Paths::expandUser(trim($value));
        if (!Paths::isAbsolute($path)) {
            $path = $dataDir . '/' . $path;
        }
        return Paths::resolve($path);
    }

    private static function atomicWrite(string $path, string $text): void
    {
        try {
            Paths::ensureDirectory(dirname($path));
        } catch (\RuntimeException $error) {
            throw new VolumeError(
                "compose-overlay could not create " . dirname($path) . "; check permissions, then run up again",
                0,
                $error
            );
        }

        $temporary = @tempnam(dirname($path), '.' . basename($path) . '.');
        if ($temporary === false) {
            throw new VolumeError(
                "compose-overlay could not write {$path}; check permissions, then run up again"
            );
        }
        try {
            if (@file_put_contents($temporary, $text) === false || !@rename($temporary, $path)) {
                throw new VolumeError(
                    "compose-overlay could not write {$path}; check permissions, then run up again"
                );
            }
            $temporary = null;
        } finally {
            if ($temporary !== null && file_exists($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
