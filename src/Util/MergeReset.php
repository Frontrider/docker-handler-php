<?php

declare(strict_types=1);

namespace DockerHandler\Util;

final class MergeReset
{
    private static ?self $instance = null;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }
}
