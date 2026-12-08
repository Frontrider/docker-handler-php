<?php

declare(strict_types=1);

namespace DockerHandler\Project;

use DockerHandler\Compose\ComposeModel;
use DockerHandler\Exception\ComposeModelError;
use DockerHandler\Exception\ProjectError;
use DockerHandler\Util\Paths;

final class ProjectResolver
{
    /** @var list<string> */
    public const COMPOSE_FILENAMES = [
        'compose.yaml',
        'compose.yml',
        'docker-compose.yaml',
        'docker-compose.yml',
    ];

    private const PROJECT_NAME_PATTERN = '/^[a-z0-9][a-z0-9_-]*$/';

    /**
     * @param list<string>|null $composeFiles
     */
    public static function resolveProject(
        ?string $path = null,
        ?string $composeFile = null,
        ?array $composeFiles = null,
        ?string $projectName = null,
        ?string $envFile = null,
    ): Project {
        if ($composeFile !== null && $composeFiles !== null) {
            throw new ProjectError('pass either --file once or --file multiple times, not both');
        }

        $base = $path !== null ? Paths::expandUser($path) : Paths::cwd();

        if (is_file($base)) {
            if ($composeFile !== null || $composeFiles !== null) {
                throw new ProjectError(
                    "{$base} is already a compose file; do not pass --file as well"
                );
            }
            $files = [self::absolute($base)];
            $directory = dirname($files[0]);
        } else {
            $directory = self::absolute($base);
            if (!file_exists($directory)) {
                throw new ProjectError("target folder does not exist: {$directory}");
            }
            if (!is_dir($directory)) {
                throw new ProjectError("target is not a folder: {$directory}");
            }
            $files = self::findComposeFiles($directory, $composeFile, $composeFiles);
        }

        return new Project(
            directory: $directory,
            composeFile: $files[0],
            projectName: self::validateProjectName($projectName),
            envFile: self::resolveEnvFile($directory, $envFile),
            composeFiles: $files,
        );
    }

    private static function absolute(string $path): string
    {
        return Paths::resolve($path);
    }

    private static function findComposeFile(string $directory, ?string $explicit): string
    {
        if ($explicit !== null) {
            $candidate = self::within($directory, $explicit);
            if (!is_file($candidate)) {
                throw new ProjectError("compose file not found: {$candidate}");
            }
            return $candidate;
        }
        return self::findDefaultComposeFile($directory);
    }

    private static function findDefaultComposeFile(string $directory): string
    {
        foreach (self::COMPOSE_FILENAMES as $name) {
            $candidate = $directory . '/' . $name;
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        return self::missingComposeFile($directory);
    }

    /**
     * @param list<string>|null $composeFiles
     * @return list<string>
     */
    private static function findComposeFiles(
        string $directory,
        ?string $composeFile,
        ?array $composeFiles
    ): array {
        if ($composeFiles !== null) {
            return self::resolveComposeFiles($directory, $composeFiles);
        }
        if ($composeFile !== null) {
            return self::resolveComposeFiles($directory, [$composeFile]);
        }

        $configured = getenv('COMPOSE_FILE');
        if (is_string($configured) && $configured !== '') {
            $items = [];
            foreach (explode(PATH_SEPARATOR, $configured) as $item) {
                if (trim($item) !== '') {
                    $items[] = $item;
                }
            }
            return self::resolveComposeFiles($directory, $items);
        }

        $main = self::findDefaultComposeFile($directory);
        foreach ([
            'compose.override.yaml',
            'compose.override.yml',
            'docker-compose.override.yaml',
            'docker-compose.override.yml',
        ] as $name) {
            $candidate = $directory . '/' . $name;
            if (is_file($candidate)) {
                return [$main, $candidate];
            }
        }
        return [$main];
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private static function resolveComposeFiles(string $directory, array $values): array
    {
        if ($values === []) {
            throw new ProjectError('--file needs at least one compose file');
        }
        $files = [];
        foreach ($values as $value) {
            if ($value === '-') {
                throw new ProjectError('compose files from stdin are not supported');
            }
            $candidate = self::within($directory, $value);
            if (!is_file($candidate)) {
                throw new ProjectError("compose file not found: {$candidate}");
            }
            $files[] = $candidate;
        }
        return $files;
    }

    private static function missingComposeFile(string $directory): never
    {
        $lookedFor = implode(', ', self::COMPOSE_FILENAMES);
        throw new ProjectError(
            "no compose file found in {$directory} (looked for: {$lookedFor}); pass --file to point at a different one"
        );
    }

    private static function resolveEnvFile(string $directory, ?string $envFile): ?string
    {
        if ($envFile === null) {
            return null;
        }
        $candidate = self::within($directory, $envFile);
        if (!is_file($candidate)) {
            throw new ProjectError("env file not found: {$candidate}");
        }
        return $candidate;
    }

    private static function within(string $directory, string $path): string
    {
        $candidate = Paths::expandUser($path);
        if (!Paths::isAbsolute($candidate)) {
            $candidate = $directory . '/' . $candidate;
        }
        return self::absolute($candidate);
    }

    private static function validateProjectName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }
        if (preg_match(self::PROJECT_NAME_PATTERN, $name) !== 1) {
            throw new ProjectError(
                "invalid project name '{$name}': use lowercase letters, digits, '-' and '_', starting with a letter or digit"
            );
        }
        return $name;
    }

    public static function normalizeProjectName(string $name): string
    {
        $normalized = preg_replace('/[^-_a-z0-9]/', '', strtolower($name));
        return ($normalized === null || $normalized === '') ? 'default' : $normalized;
    }

    public static function expandIncludes(Project $project): Project
    {
        if ($project->expanded) {
            return $project;
        }

        $expanded = [];
        $included = [];
        foreach ($project->composeFiles() as $composeFile) {
            $seen = [];
            $includes = self::collectIncludes($composeFile, [], $seen);
            foreach ($includes as $include) {
                $expanded[] = $include;
                $included[] = $include;
            }
            $expanded[] = $composeFile;
        }

        return new Project(
            directory: $project->directory,
            composeFile: $project->composeFile,
            projectName: $project->projectName,
            envFile: $project->envFile,
            includedFiles: $included,
            composeFiles: $expanded,
            expanded: true,
        );
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    public static function mergeComposeDocuments(array $base, array $override): array
    {
        return ComposeModel::mergeDocuments($base, $override);
    }

    /**
     * @return array<string, mixed>
     */
    public static function loadComposeDocument(Project $project): array
    {
        $project = self::expandIncludes($project);
        try {
            [$document] = ComposeModel::loadComposeFiles(
                $project->composeFiles(),
                $project->directory,
                $project->envFile !== null ? [$project->envFile] : []
            );
        } catch (ComposeModelError $error) {
            throw new ProjectError($error->getMessage(), 0, $error);
        }
        return $document;
    }

    /**
     * @param list<string> $stack
     * @param array<string, true> $seen
     * @return list<string>
     */
    private static function collectIncludes(string $composeFile, array $stack, array &$seen): array
    {
        $document = self::loadComposeYaml($composeFile);
        $entries = $document['include'] ?? null;
        if ($entries === null) {
            return [];
        }
        if (!is_array($entries) || !array_is_list($entries)) {
            $entries = [$entries];
        }

        $included = [];
        foreach ($entries as $entry) {
            foreach (self::includePaths($entry, $composeFile) as $path) {
                if (in_array($path, $stack, true)) {
                    $chain = implode(' -> ', [...$stack, $path]);
                    throw new ProjectError("compose include cycle: {$chain}");
                }
                if (isset($seen[$path])) {
                    continue;
                }
                $seen[$path] = true;
                foreach (self::collectIncludes($path, [...$stack, $composeFile], $seen) as $nested) {
                    $included[] = $nested;
                }
                $included[] = $path;
            }
        }
        return $included;
    }

    /**
     * @return list<string>
     */
    private static function includePaths(mixed $entry, string $composeFile): array
    {
        if (is_string($entry)) {
            $raw = $entry;
        } elseif (is_array($entry)) {
            $unknown = array_diff(array_keys($entry), ['path']);
            if ($unknown !== []) {
                throw new ProjectError(
                    "{$composeFile}: include option(s) " . implode(', ', $unknown)
                    . " are not supported by compose-overlay; use only 'path'"
                );
            }
            $raw = $entry['path'] ?? null;
        } else {
            throw new ProjectError(
                "{$composeFile}: include entries must be a path or a mapping with a 'path' key"
            );
        }

        $values = is_string($raw) ? [$raw] : $raw;
        if (!is_array($values) || !array_is_list($values)) {
            throw new ProjectError(
                "{$composeFile}: include 'path' must be a string or a list of strings"
            );
        }

        $paths = [];
        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '') {
                throw new ProjectError(
                    "{$composeFile}: include paths must be non-empty strings"
                );
            }
            if (str_contains($value, '$')) {
                throw new ProjectError(
                    "{$composeFile}: include path '{$value}' uses interpolation, which compose-overlay does not expand; use a literal path"
                );
            }
            $candidate = Paths::expandUser(trim($value));
            if (!Paths::isAbsolute($candidate)) {
                $candidate = dirname($composeFile) . '/' . $candidate;
            }
            foreach (self::resolveIncludePath($candidate, $composeFile) as $resolved) {
                $paths[] = $resolved;
            }
        }
        return $paths;
    }

    /**
     * @return list<string>
     */
    private static function resolveIncludePath(string $candidate, string $composeFile): array
    {
        $resolved = Paths::resolve($candidate);
        if (is_dir($resolved)) {
            try {
                return [self::findComposeFile($resolved, null)];
            } catch (ProjectError $error) {
                throw new ProjectError("{$composeFile}: {$error->getMessage()}", 0, $error);
            }
        }
        if (!is_file($resolved)) {
            throw new ProjectError(
                "{$composeFile}: included compose file not found: {$resolved}"
            );
        }
        return [$resolved];
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadComposeYaml(string $path): array
    {
        try {
            return ComposeModel::loadYaml($path);
        } catch (ComposeModelError $error) {
            throw new ProjectError($error->getMessage(), 0, $error);
        }
    }
}
