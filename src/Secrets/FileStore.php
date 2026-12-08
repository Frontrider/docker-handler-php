<?php

declare(strict_types=1);

namespace DockerHandler\Secrets;

use DockerHandler\Exception\SecretError;
use DockerHandler\Util\Json;
use DockerHandler\Util\Paths;

final class FileStore
{
    public const MAPPING_VERSION = 1;

    /**
     * @param array<string, mixed> $document
     * @param array<string, string> $entries
     */
    public function __construct(
        public readonly string $dataDir,
        public readonly string $filename,
        public readonly string $section,
        public array $document,
        public array $entries,
        public bool $dirty = false,
    ) {
    }

    public function path(): string
    {
        return $this->dataDir . '/' . $this->filename;
    }

    public static function load(string $dataDir, string $filename, string $section): self
    {
        $path = $dataDir . '/' . $filename;
        if (!file_exists($path)) {
            return new self($dataDir, $filename, $section, [], []);
        }

        $text = @file_get_contents($path);
        if ($text === false) {
            throw new SecretError(
                "cannot read {$section} map {$path}: check permissions; fix the JSON or restore the file, then run up again"
            );
        }
        try {
            $document = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new SecretError(
                "cannot read {$section} map {$path}: {$error->getMessage()}; fix the JSON or restore the file, then run up again"
            );
        }
        if (!is_array($document) || ($document !== [] && array_is_list($document))) {
            throw new SecretError(
                "{$section} map {$path} must contain a JSON object; fix the file, then run up again"
            );
        }

        $raw = $document[$section] ?? [];
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            throw new SecretError(
                "{$section} map {$path}: '{$section}' must be an object; fix the file, then run up again"
            );
        }

        $entries = [];
        foreach ($raw as $name => $value) {
            if (!is_string($name) || !is_string($value) || trim($value) === '') {
                throw new SecretError(
                    "{$section} map {$path}: entry '{$name}' must map to a file path; use a string path, then run up again"
                );
            }
            $entries[$name] = self::mappingPath($dataDir, $value);
        }

        return new self($dataDir, $filename, $section, $document, $entries);
    }

    public function get(string $name): ?string
    {
        return $this->entries[$name] ?? null;
    }

    public function put(string $name, string $path): void
    {
        if (!array_key_exists($name, $this->entries)) {
            $this->entries[$name] = $path;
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
        ksort($this->entries, SORT_STRING);
        $document[$this->section] = $this->entries;
        self::atomicWrite($this->path(), Json::encode($document) . "\n");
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
            throw new SecretError(
                "compose-overlay could not create " . dirname($path) . "; check permissions, then run up again",
                0,
                $error
            );
        }

        $temporary = @tempnam(dirname($path), '.' . basename($path) . '.');
        if ($temporary === false) {
            throw new SecretError(
                "compose-overlay could not write {$path}; check permissions, then run up again"
            );
        }
        try {
            if (@file_put_contents($temporary, $text) === false || !@rename($temporary, $path)) {
                throw new SecretError(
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
