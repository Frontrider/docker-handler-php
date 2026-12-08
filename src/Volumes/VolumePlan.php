<?php

declare(strict_types=1);

namespace DockerHandler\Volumes;

final class VolumePlan
{
    /**
     * @param array<string, string> $mappings
     * @param list<string> $warnings
     */
    public function __construct(
        public readonly string $dataDir,
        public readonly array $mappings = [],
        public readonly array $warnings = [],
    ) {
    }
}
