<?php

declare(strict_types=1);

namespace SalesAgent;

/**
 * Minimal .env loader (no dependency): KEY=VALUE lines, "#" comments, optional quotes.
 * Real environment variables always win over the file.
 */
final class Env
{
    /** @var array<string, string> */
    private static array $vars = [];

    public static function load(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            return;
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return;
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }
            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }
            $key = trim(substr($line, 0, $eq));
            if (preg_match('/^[A-Z][A-Z0-9_]*$/', $key) !== 1) {
                continue;
            }
            $value = self::parseValue(trim(substr($line, $eq + 1)));
            if (getenv($key) !== false) {
                continue;
            }
            self::$vars[$key] = $value;
        }
    }

    public static function get(string $key, string $default = ''): string
    {
        $value = getenv($key);
        if ($value !== false) {
            return $value;
        }

        return self::$vars[$key] ?? $default;
    }

    private static function parseValue(string $value): string
    {
        $len = strlen($value);
        if ($len >= 2 && $value[0] === '"' && $value[$len - 1] === '"') {
            return str_replace(['\\n', '\\"'], ["\n", '"'], substr($value, 1, -1));
        }
        if ($len >= 2 && $value[0] === "'" && $value[$len - 1] === "'") {
            return substr($value, 1, -1);
        }
        $hash = strpos($value, ' #');
        if ($hash !== false) {
            $value = rtrim(substr($value, 0, $hash));
        }

        return $value;
    }
}
