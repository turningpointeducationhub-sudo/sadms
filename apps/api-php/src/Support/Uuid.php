<?php declare(strict_types=1);

namespace App\Support;

/**
 * UUID v4.
 *
 * Written out rather than pulled from a package: shared hosting frequently has
 * no Composer, and this is thirty lines against a dependency that would have to
 * be vendored by hand.
 */
final class Uuid
{
    public static function v4(): string
    {
        // random_bytes is cryptographically secure; mt_rand is not, and these
        // ids are used as capability tokens for uploaded files.
        $data = random_bytes(16);

        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);  // version 4
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);  // variant 1

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    public static function isValid(string $value): bool
    {
        return (bool) preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $value
        );
    }
}
