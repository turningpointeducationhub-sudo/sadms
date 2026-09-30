<?php declare(strict_types=1);

namespace App\Core;

final class Request
{
    private array $body;
    private array $query;

    public function __construct()
    {
        $this->query = $_GET;

        $raw = file_get_contents('php://input') ?: '';
        $decoded = $raw === '' ? [] : json_decode($raw, true);

        // A multipart upload arrives in $_POST, not as a JSON body.
        $this->body = is_array($decoded) ? $decoded : $_POST;
    }

    public function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    public function path(): string
    {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

        // The API is mounted under /api/v1 whether it sits at the domain root
        // or in a subdirectory; strip it so routes read as they do in the
        // frontend's fetch calls.
        if (str_starts_with($path, '/api/v1')) {
            $path = substr($path, 7);
        }

        return rtrim($path, '/') ?: '/';
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $default;
    }

    public function all(): array
    {
        return $this->body;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    public function queryAll(): array
    {
        return $this->query;
    }

    public function bearerToken(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? '';

        // Apache on shared hosting frequently strips Authorization unless the
        // rewrite passes it through explicitly; .htaccess handles that.
        if ($header === '' && function_exists('apache_request_headers')) {
            $headers = array_change_key_case(apache_request_headers(), CASE_LOWER);
            $header = $headers['authorization'] ?? '';
        }

        return preg_match('/^Bearer\s+(.+)$/i', $header, $m) === 1 ? $m[1] : null;
    }

    public function ip(): string
    {
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    public function userAgent(): string
    {
        return substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);
    }
}
