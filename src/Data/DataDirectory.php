<?php

declare(strict_types=1);

namespace DockerHandler\Data;

use DockerHandler\Exception\DataError;
use DockerHandler\Util\Paths;

final class DataDirectory
{
    public const DATA_ENV = 'COMPOSE_OVERLAY_DATA';

    public static function resolveDataDir(?string $explicit = null): string
    {
        $raw = trim((string) $explicit);
        if ($raw === '') {
            $raw = trim((string) (getenv(self::DATA_ENV) ?: ''));
        }

        if ($raw !== '') {
            $path = Paths::expandUser($raw);
            if (!Paths::isAbsolute($path)) {
                $path = Paths::cwd() . '/' . $path;
            }
            $path = Paths::resolve($path);
            if (file_exists($path) && !is_dir($path)) {
                throw new DataError(
                    "the data folder is not a directory: {$path}; choose a folder with --data or COMPOSE_OVERLAY_DATA"
                );
            }
            return $path;
        }

        $xdg = trim((string) (getenv('XDG_DATA_HOME') ?: ''));
        if ($xdg !== '') {
            $base = Paths::expandUser($xdg);
            if (!Paths::isAbsolute($base)) {
                $base = Paths::cwd() . '/' . $base;
            }
        } else {
            $base = Paths::home() . '/.local/share';
        }

        return Paths::resolve($base . '/compose-overlay');
    }
}
