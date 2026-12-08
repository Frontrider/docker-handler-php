<?php

declare(strict_types=1);

namespace DockerHandler\Util;

final class Shell
{
    /**
     * Split a command line into arguments using POSIX shell quoting rules.
     *
     * @return list<string>
     */
    public static function split(string $line): array
    {
        $args = [];
        $current = '';
        $started = false;
        $quote = null;
        $length = strlen($line);

        for ($i = 0; $i < $length; $i++) {
            $char = $line[$i];

            if ($quote === "'") {
                if ($char === "'") {
                    $quote = null;
                } else {
                    $current .= $char;
                }
                $started = true;
                continue;
            }

            if ($quote === '"') {
                if ($char === '"') {
                    $quote = null;
                } elseif ($char === '\\' && $i + 1 < $length
                    && in_array($line[$i + 1], ['"', '\\', '$', '`', "\n"], true)
                ) {
                    $current .= $line[++$i];
                } else {
                    $current .= $char;
                }
                $started = true;
                continue;
            }

            if ($char === "'" || $char === '"') {
                $quote = $char;
                $started = true;
                continue;
            }

            if ($char === '\\' && $i + 1 < $length) {
                $current .= $line[++$i];
                $started = true;
                continue;
            }

            if (ctype_space($char)) {
                if ($started) {
                    $args[] = $current;
                    $current = '';
                    $started = false;
                }
                continue;
            }

            $current .= $char;
            $started = true;
        }

        if ($quote !== null) {
            throw new \InvalidArgumentException('no closing quotation');
        }
        if ($started) {
            $args[] = $current;
        }
        return $args;
    }

    public static function join(array $argv): string
    {
        return implode(' ', array_map(static function (string $arg): string {
            if ($arg === '') {
                return "''";
            }
            if (preg_match('/^[A-Za-z0-9_@%+=:,.\/-]+$/', $arg) === 1) {
                return $arg;
            }
            return "'" . str_replace("'", "'\\''", $arg) . "'";
        }, $argv));
    }
}
