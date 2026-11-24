<?php declare(strict_types=1);

namespace App\Assistant;

use App\Core\Config;

/**
 * P22 — SADMS Help Assistant settings (server .env). Guided help only: fixed help topics plus authorised read-only
 * SADMS lookups. There is NO AI provider, API key, model or paid service, and the code makes no external requests.
 *
 *   ASSISTANT_MODE                 guided (default) | off
 *   ASSISTANT_MAX_INPUT_CHARS      longest typed question accepted (default 300)
 *   ASSISTANT_RATE_PER_USER_HOUR   requests per user per hour (default 120)
 *   ASSISTANT_RATE_PER_TENANT_DAY  requests per company per India-time day (default 5000)
 *   ASSISTANT_RETENTION_DAYS       conversations kept (default 90; scripts/assistant_purge.php)
 */
final class AssistantConfig
{
    public static function enabled(): bool
    {
        return strtolower(trim((string) Config::get('ASSISTANT_MODE', 'guided'))) !== 'off';
    }

    public static function int(string $key, int $default, int $min, int $max): int
    {
        $v = Config::get($key, null);
        $n = is_numeric($v) ? (int) $v : $default;

        return max($min, min($max, $n));
    }

    public static function maxInputChars(): int { return self::int('ASSISTANT_MAX_INPUT_CHARS', 300, 50, 2000); }
    public static function ratePerUserHour(): int { return self::int('ASSISTANT_RATE_PER_USER_HOUR', 120, 1, 10000); }
    public static function ratePerTenantDay(): int { return self::int('ASSISTANT_RATE_PER_TENANT_DAY', 5000, 1, 1000000); }
    public static function retentionDays(): int { return self::int('ASSISTANT_RETENTION_DAYS', 90, 1, 3650); }
}
