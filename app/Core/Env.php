<?php

namespace App\Core;

class Env
{
    public static function load(string $filePath): void
    {
        if (!is_file($filePath)) {
            return;
        }

        $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '' || strpos($line, '#') === 0 || strpos($line, '=') === false) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = self::cleanValue(trim($value));

            $_ENV[$key] = $value;
            putenv($key . '=' . $value);
        }

        // config/*.php le o .env: o que ja foi carregado antes (ex.: pelo
        // ErrorHandler, que sobe antes do .env) ficou com os valores velhos.
        Config::reset();
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $value = $_ENV[$key] ?? getenv($key);

        if ($value === false || $value === null) {
            return $default;
        }

        return (string) $value;
    }

    public static function cleanValue(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $first = substr($value, 0, 1);
        $last = substr($value, -1);

        if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
            $unquoted = substr($value, 1, -1);
            return str_replace(['\\"', '\\\\'], ['"', '\\'], $unquoted);
        }

        return $value;
    }
}

