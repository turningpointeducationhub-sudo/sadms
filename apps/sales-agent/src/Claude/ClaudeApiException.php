<?php

declare(strict_types=1);

namespace SalesAgent\Claude;

final class ClaudeApiException extends \RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /**
     * True when the API refused a replayed thinking block because the conversation before it changed
     * (preserved thinking's history check). The agent recovers by dropping thinking blocks once.
     */
    public function isThinkingBindingError(): bool
    {
        return $this->status === 400
            && (str_contains($this->getMessage(), 'bound to a different conversation')
                || str_contains($this->getMessage(), 'Invalid `signature` in `thinking` block'));
    }
}
