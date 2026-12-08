<?php

declare(strict_types=1);

namespace DockerHandler\Project;

final class Project
{
    /**
     * @param list<string> $includedFiles
     * @param list<string> $composeFiles
     */
    public function __construct(
        public readonly string $directory,
        public readonly string $composeFile,
        public readonly ?string $projectName = null,
        public readonly ?string $envFile = null,
        public readonly array $includedFiles = [],
        public readonly array $composeFiles = [],
        public readonly bool $expanded = false,
    ) {
        if ($this->composeFiles === []) {
            // Readonly property promotion prevents reassignment, so callers
            // should use ProjectResolver for the defaulting behavior.
        }
    }

    /**
     * @return list<string>
     */
    public function composeFiles(): array
    {
        return $this->composeFiles === [] ? [$this->composeFile] : $this->composeFiles;
    }
}
