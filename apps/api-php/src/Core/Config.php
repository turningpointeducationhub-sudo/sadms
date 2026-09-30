<?php declare(strict_types=1);

namespace App\Core;

/**
 * Environment configuration.
 *
 * Reads a .env file when present and falls back to real environment variables,
 * so the same code works under Apache on shared hosting (where .env is the only
 * option) and in a container (where variables are injected).
 */
final class Config
{
    /** @var array<string,string> */
    private static array $values = [];
    private static bool $loaded = false;

    public static function load(string $path): void
    {
        if (is_readable($path)) {
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }

                [$key, $value] = array_pad(explode('=', $line, 2), 2, '');
                self::$values[trim($key)] = trim(trim($value), "\"'");
            }
        }

        self::$loaded = true;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        if (!self::$loaded) {
            self::load(dirname(__DIR__, 2) . '/.env');
        }

        return self::$values[$key] ?? getenv($key) ?: $default;
    }

    public static function isProduction(): bool
    {
        return self::get('APP_ENV', 'development') === 'production';
    }
}
