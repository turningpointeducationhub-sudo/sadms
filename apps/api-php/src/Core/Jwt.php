<?php declare(strict_types=1);

namespace App\Core;

/**
 * HS256 JWT, hand-rolled.
 *
 * Thirty lines against a Composer dependency that shared hosting would make us
 * vendor by hand. The parts that matter are the parts people get wrong:
 * base64URL (not base64), a constant-time signature comparison, and rejecting
 * any algorithm the token itself proposes.
 */
final class Jwt
{
    public static function issue(array $claims, int $ttlSeconds): string
    {
        $now = time();
        $payload = $claims + ['iat' => $now, 'exp' => $now + $ttlSeconds];

        $header = self::b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = self::b64(json_encode($payload));
        $signature = self::b64(hash_hmac('sha256', "$header.$body", self::secret(), true));

        return "$header.$body.$signature";
    }

    /** @return array<string,mixed>|null Null when absent, malformed or expired. */
    public static function verify(?string $token): ?array
    {
        if ($token === null || substr_count($token, '.') !== 2) {
            return null;
        }

        [$header, $body, $signature] = explode('.', $token);

        /*
         * The algorithm is fixed here, never read from the token. A token that
         * declares "alg":"none" — or a weaker algorithm — must not be able to
         * talk us into accepting it. This is the classic JWT bypass.
         */
        $expected = self::b64(hash_hmac('sha256', "$header.$body", self::secret(), true));

        // hash_equals, not ===, so a comparison cannot be timed to leak the
        // signature byte by byte.
        if (!hash_equals($expected, $signature)) {
            return null;
        }

        $claims = json_decode(self::unb64($body), true);
        if (!is_array($claims)) {
            return null;
        }

        if (isset($claims['exp']) && time() >= (int) $claims['exp']) {
            return null;
        }

        return $claims;
    }

    private static function secret(): string
    {
        $secret = Config::get('JWT_SECRET', '');

        if ($secret === null || strlen($secret) < 32) {
            throw new \RuntimeException('JWT_SECRET must be set and at least 32 characters.');
        }

        return $secret;
    }

    private static function b64(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function unb64(string $data): string
    {
        return base64_decode(strtr($data, '-_', '+/')) ?: '';
    }
}
