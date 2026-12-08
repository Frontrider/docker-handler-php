<?php

declare(strict_types=1);

namespace DockerHandler\Util;

final class Executable
{
    public static function which(string $program): ?string
    {
        if ($program === '') {
            return null;
        }
        if (str_contains($program, '/')) {
            $candidate = Paths::expandUser($program);
            return is_file($candidate) && is_executable($candidate) ? $candidate : null;
        }

        $paths = getenv('PATH');
        if (!is_string($paths) || $paths === '') {
            return null;
        }
        foreach (explode(PATH_SEPARATOR, $paths) as $directory) {
            if ($directory === '') {
                $directory = '.';
            }
            $candidate = rtrim($directory, '/') . '/' . $program;
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    public static function isExecutable(string $program): bool
    {
        if (str_contains($program, '/')) {
            $candidate = Paths::expandUser($program);
            return is_file($candidate) && is_executable($candidate);
        }
        return self::which($program) !== null;
    }
}
