<?php

declare(strict_types=1);

namespace SalesAgent\Agent;

/**
 * Cleans what the model passes to save_lead. Model output is untrusted input: every field is
 * type-checked, trimmed, stripped of control characters and length-limited before it is stored.
 */
final class LeadValidator
{
    public const TEXT_LIMITS = [
        'name' => 100, 'business_name' => 150, 'city' => 80, 'state' => 80, 'role' => 80,
        'products' => 300, 'current_system' => 300, 'pain_points' => 600, 'notes' => 1000,
    ];

    public const ENUMS = [
        'business_type' => ['distributor', 'wholesaler', 'super_stockist', 'manufacturer', 'retailer', 'other'],
        'interest_level' => ['cold', 'warm', 'hot'],
        'preferred_language' => ['english', 'hindi', 'marathi', 'other'],
    ];

    public const COUNTS = ['salesmen_count', 'drivers_count', 'retailers_count', 'vehicles_count'];

    /**
     * @param array<string, mixed> $input
     * @return array{0: array<string, mixed>, 1: list<string>} [clean fields, problems]
     */
    public static function clean(array $input): array
    {
        $clean = [];
        $problems = [];

        foreach (self::TEXT_LIMITS as $field => $limit) {
            if (!array_key_exists($field, $input) || $input[$field] === null) {
                continue;
            }
            if (!is_string($input[$field])) {
                $problems[] = "{$field} must be text";
                continue;
            }
            $value = self::text($input[$field], $limit);
            if ($value !== '') {
                $clean[$field] = $value;
            }
        }

        if (isset($input['phone']) && $input['phone'] !== '') {
            $phone = is_string($input['phone']) || is_int($input['phone']) ? self::normalizePhone((string) $input['phone']) : null;
            if ($phone === null) {
                $problems[] = 'phone does not look like a valid mobile number; ask the visitor to confirm their 10-digit number';
            } else {
                $clean['phone'] = $phone;
            }
        }

        if (isset($input['email']) && $input['email'] !== '') {
            $email = is_string($input['email']) ? trim($input['email']) : '';
            if (strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $clean['email'] = strtolower($email);
            } else {
                $problems[] = 'email does not look valid';
            }
        }

        foreach (self::ENUMS as $field => $allowed) {
            if (!isset($input[$field])) {
                continue;
            }
            if (is_string($input[$field]) && in_array($input[$field], $allowed, true)) {
                $clean[$field] = $input[$field];
            } else {
                $problems[] = "{$field} must be one of: " . implode(', ', $allowed);
            }
        }

        foreach (self::COUNTS as $field) {
            if (!isset($input[$field])) {
                continue;
            }
            $value = $input[$field];
            if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                $number = (int) $value;
                if ($number >= 0 && $number <= 100000) {
                    $clean[$field] = $number;
                    continue;
                }
            }
            $problems[] = "{$field} must be a whole number";
        }

        if (array_key_exists('consent_to_contact', $input) && $input['consent_to_contact'] !== null) {
            if (is_bool($input['consent_to_contact'])) {
                $clean['consent_to_contact'] = $input['consent_to_contact'];
            } else {
                $problems[] = 'consent_to_contact must be true or false';
            }
        }

        return [$clean, $problems];
    }

    /**
     * Indian mobiles become +91XXXXXXXXXX. Numbers written with another country code are kept as +digits.
     */
    public static function normalizePhone(string $raw): ?string
    {
        $raw = trim($raw);
        $international = str_starts_with($raw, '+') || str_starts_with($raw, '00');
        $digits = preg_replace('/\D/', '', $raw) ?? '';
        if (str_starts_with($raw, '00')) {
            $digits = substr($digits, 2);
        }
        if (preg_match('/^[6-9]\d{9}$/', $digits) === 1) {
            return '+91' . $digits;
        }
        if (preg_match('/^0[6-9]\d{9}$/', $digits) === 1) {
            return '+91' . substr($digits, 1);
        }
        if (preg_match('/^91[6-9]\d{9}$/', $digits) === 1) {
            return '+' . $digits;
        }
        if ($international && !str_starts_with($digits, '91') && preg_match('/^[1-9]\d{7,14}$/', $digits) === 1) {
            return '+' . $digits;
        }

        return null;
    }

    public static function text(string $value, int $limit): string
    {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $value) ?? '';
        $value = preg_replace('/[ \t]+/u', ' ', $value) ?? '';
        $value = preg_replace("/\n{3,}/", "\n\n", str_replace("\r", '', $value)) ?? '';

        return trim(mb_substr(trim($value), 0, $limit));
    }
}
