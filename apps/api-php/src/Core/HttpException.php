<?php declare(strict_types=1);

namespace App\Core;

/** An error the caller can act on, as opposed to a defect on our side. */
class HttpException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function unauthorized(string $message = 'Please sign in to continue.'): self
    {
        return new self('UNAUTHORIZED', $message, 401);
    }

    /**
     * Signed out because the account was used on another device.
     *
     * Its own code rather than a plain 401, because the client has to tell
     * this apart from an ordinary expiry: one is worth explaining on the login
     * screen, the other is the everyday case of arriving without a session and
     * would be noise on every first visit.
     */
    public static function sessionTakenOver(): self
    {
        return new self(
            'SESSION_TAKEN_OVER',
            'Signed out because this account was signed in on another device.',
            401,
        );
    }

    public static function forbidden(string $message): self
    {
        return new self('FORBIDDEN', $message, 403);
    }

    /** 404 even when the row exists but belongs to someone else — confirming
     *  that it exists is itself a leak. */
    public static function notFound(string $what = 'Record'): self
    {
        return new self('NOT_FOUND', $what . ' not found.', 404);
    }

    public static function conflict(string $message): self
    {
        return new self('CONFLICT', $message, 409);
    }

    public static function validation(array $details, string $message = 'The submitted data is invalid.'): self
    {
        return new self('VALIDATION_ERROR', $message, 422, $details);
    }

    public static function businessRule(string $field, string $message): self
    {
        return new self('BUSINESS_RULE_VIOLATION', $message, 422, [$field => [$message]]);
    }
}
