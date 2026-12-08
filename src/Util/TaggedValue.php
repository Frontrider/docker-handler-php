<?php

declare(strict_types=1);

namespace DockerHandler\Util;

final class TaggedValue
{
    public function __construct(
        public readonly string $tag,
        public readonly mixed $value,
    ) {
    }
}
