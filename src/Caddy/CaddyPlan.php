<?php

declare(strict_types=1);

namespace DockerHandler\Caddy;

final class CaddyPlan
{
    /**
     * @param list<string> $sites
     * @param list<string> $warnings
     */
    public function __construct(
        public readonly string $path,
        public readonly array $sites = [],
        public readonly array $warnings = [],
    ) {
    }
}
