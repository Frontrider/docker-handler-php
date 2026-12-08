<?php

declare(strict_types=1);

namespace DockerHandler\Log;

final class LogPump
{
    /** @var array<string, int> */
    private const SIZE_UNITS = [
        'b' => 1,
        'k' => 1024,
        'kb' => 1024,
        'kib' => 1024,
        'm' => 1048576,
        'mb' => 1048576,
        'mib' => 1048576,
        'g' => 1073741824,
        'gb' => 1073741824,
        'gib' => 1073741824,
        't' => 1099511627776,
        'tb' => 1099511627776,
        'tib' => 1099511627776,
    ];

    /**
     * Parse a Docker-style size such as "10m" into bytes.
     */
    public static function parseSize(mixed $value): int
    {
        if (is_bool($value)) {
            throw new \InvalidArgumentException('invalid size: ' . var_export($value, true));
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value;
        }

        $text = strtolower(trim((string) $value));
        $units = self::SIZE_UNITS;
        uksort($units, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($units as $suffix => $multiplier) {
            if (!str_ends_with($text, $suffix)) {
                continue;
            }
            $number = trim(substr($text, 0, -strlen($suffix)));
            if ($number === '') {
                continue;
            }
            if (!self::isNumber($number)) {
                throw new \InvalidArgumentException('invalid size: ' . var_export($value, true));
            }
            return (int) ((float) $number * $multiplier);
        }

        if (!self::isNumber($text)) {
            throw new \InvalidArgumentException('invalid size: ' . var_export($value, true));
        }
        return (int) (float) $text;
    }

    private static function isNumber(string $text): bool
    {
        return preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/', $text) === 1;
    }
}
