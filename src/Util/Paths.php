<?php

declare(strict_types=1);

namespace DockerHandler\Util;

final class Paths
{
    public static function cwd(): string
    {
        $cwd = getcwd();
        return $cwd === false ? '.' : $cwd;
    }

    public static function home(): string
    {
        $home = getenv('HOME');
        if (is_string($home) && $home !== '') {
            return $home;
        }

        if (function_exists('posix_getpwuid') && function_exists('posix_getuid')) {
            $info = posix_getpwuid(posix_getuid());
            if (is_array($info) && isset($info['dir'])) {
                return (string) $info['dir'];
            }
        }
        return '/';
    }

    public static function expandUser(string $path): string
    {
        if ($path === '~' || str_starts_with($path, '~/')) {
            return self::home() . substr($path, 1);
        }
        return $path;
    }

    public static function isAbsolute(string $path): bool
    {
        return $path !== '' && $path[0] === '/';
    }

    /**
     * Resolve a path the way Python's Path.resolve() does for the cases we use.
     */
    public static function resolve(string $path, ?string $base = null): string
    {
        $path = self::expandUser($path);
        if ($path === '') {
            return self::cwd();
        }

        if (!self::isAbsolute($path)) {
            $path = rtrim($base ?? self::cwd(), '/') . '/' . $path;
        }

        return self::canonical($path);
    }

    private static function canonical(string $path): string
    {
        $path = self::normalize($path);
        if (file_exists($path) || is_link($path)) {
            $real = realpath($path);
            if ($real !== false) {
                return $real;
            }
        }

        $parent = dirname($path);
        if ($parent === $path || $parent === '.' || $parent === '') {
            return $path;
        }

        return rtrim(self::canonical($parent), '/') . '/' . basename($path);
    }

    /**
     * Collapse "." and ".." without touching the filesystem.
     */
    public static function normalize(string $path): string
    {
        $absolute = self::isAbsolute($path);
        $parts = explode('/', str_replace('\\', '/', $path));
        $stack = [];
        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($stack !== [] && end($stack) !== '..') {
                    array_pop($stack);
                } elseif (!$absolute) {
                    $stack[] = '..';
                }
                continue;
            }
            $stack[] = $part;
        }

        $joined = implode('/', $stack);
        if ($absolute) {
            return '/' . $joined;
        }
        return $joined === '' ? '.' : $joined;
    }

    public static function isRelativeTo(string $path, string $base): bool
    {
        $path = rtrim(self::resolve($path), '/');
        $base = rtrim(self::resolve($base), '/');
        if ($path === $base) {
            return true;
        }
        return str_starts_with($path . '/', $base . '/');
    }

    /**
     * Compare paths lexically, without following symlinks in either path.
     */
    public static function isRelativeToLexical(string $path, string $base): bool
    {
        $path = rtrim(self::normalize($path), '/');
        $base = rtrim(self::normalize($base), '/');
        if ($base === '') {
            return true;
        }
        if ($path === $base) {
            return true;
        }
        return str_starts_with($path . '/', $base . '/');
    }

    public static function ensureDirectory(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0777, true) && !is_dir($path)) {
            throw new \RuntimeException('cannot create directory: ' . $path);
        }
    }

    public static function isDirectoryEmpty(string $path): bool
    {
        if (!is_dir($path)) {
            return false;
        }
        $entries = scandir($path);
        if ($entries === false) {
            return false;
        }
        return count($entries) <= 2;
    }
}
