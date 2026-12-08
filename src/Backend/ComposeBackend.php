<?php

declare(strict_types=1);

namespace DockerHandler\Backend;

use DockerHandler\Util\Shell;

final class ComposeBackend
{
    /**
     * @param list<string> $command
     */
    public function __construct(
        public readonly array $command,
        public readonly string $kind = 'unknown',
    ) {
    }

    public function __toString(): string
    {
        return Shell::join($this->command);
    }
}
