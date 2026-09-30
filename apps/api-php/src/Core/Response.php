<?php declare(strict_types=1);

namespace App\Core;

/**
 * The JSON envelope.
 *
 * Byte-identical to what the Node API returned, because the existing React
 * frontend is built against it. Every deviation here is a screen that breaks.
 */
final class Response
{
    public static function json(mixed $data, int $status = 200, array $meta = []): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');

        $body = ['success' => true, 'data' => $data];
        if ($meta !== []) {
            $body['meta'] = $meta;
        }

        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function created(mixed $data): never
    {
        self::json($data, 201);
    }

    public static function noContent(): never
    {
        http_response_code(204);
        exit;
    }

    /** @param array<string,array<int,string>> $details */
    public static function error(string $code, string $message, int $status, array $details = []): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');

        $error = ['code' => $code, 'message' => $message];
        if ($details !== []) {
            // Keyed by field name so a form can highlight the offending input
            // rather than showing a banner.
            $error['details'] = $details;
        }

        echo json_encode(['success' => false, 'error' => $error], JSON_UNESCAPED_UNICODE);
        exit;
    }

    public static function paginated(array $items, int $total, int $page, int $perPage): never
    {
        self::json($items, 200, [
            'page' => $page,
            'perPage' => $perPage,
            'total' => $total,
            'totalPages' => $perPage > 0 ? (int) ceil($total / $perPage) : 0,
        ]);
    }
}
