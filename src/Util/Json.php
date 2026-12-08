<?php

declare(strict_types=1);

namespace DockerHandler\Util;

final class Json
{
    /**
     * Encode with the two-space indentation Python's json.dumps(indent=2) uses.
     */
    public static function encode(mixed $value): string
    {
        return self::encodeValue($value, 0);
    }

    private static function encodeValue(mixed $value, int $depth): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            if (is_nan($value) || is_infinite($value)) {
                return 'null';
            }
            $encoded = json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
            return $encoded === false ? 'null' : $encoded;
        }
        if (is_string($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            return $encoded === false ? '""' : $encoded;
        }
        if (!is_array($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            return $encoded === false ? 'null' : $encoded;
        }

        $indent = str_repeat('  ', $depth);
        $childIndent = str_repeat('  ', $depth + 1);

        if (self::isList($value)) {
            if ($value === []) {
                return '[]';
            }
            $items = array_map(
                static fn (mixed $item): string => self::encodeValue($item, $depth + 1),
                $value
            );
            return "[\n" . $childIndent . implode(",\n" . $childIndent, $items) . "\n" . $indent . ']';
        }

        if ($value === []) {
            return '{}';
        }
        $items = [];
        foreach ($value as $key => $item) {
            $keyJson = json_encode((string) $key, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $items[] = $childIndent . $keyJson . ': ' . self::encodeValue($item, $depth + 1);
        }
        return "{\n" . implode(",\n", $items) . "\n" . $indent . '}';
    }

    private static function isList(array $value): bool
    {
        if ($value === []) {
            return true;
        }
        return array_is_list($value);
    }
}
