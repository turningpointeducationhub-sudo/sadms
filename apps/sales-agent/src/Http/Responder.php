<?php

declare(strict_types=1);

namespace SalesAgent\Http;

final class Responder
{
    /** @param array{status: int, headers: array<string, string>, body: string} $response */
    public static function send(array $response): void
    {
        http_response_code($response['status']);
        foreach ($response['headers'] as $name => $value) {
            header($name . ': ' . str_replace(["\r", "\n"], '', $value));
        }
        echo $response['body'];
    }

    /** The visitor's IP: REMOTE_ADDR, or a trusted proxy header when CLIENT_IP_HEADER is set. */
    public static function clientIp(string $trustedHeader = ''): string
    {
        if ($trustedHeader !== '') {
            $key = 'HTTP_' . strtoupper(str_replace('-', '_', $trustedHeader));
            $value = trim(explode(',', (string) ($_SERVER[$key] ?? ''))[0]);
            if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
                return $value;
            }
        }
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

        return filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : 'unknown';
    }
}
