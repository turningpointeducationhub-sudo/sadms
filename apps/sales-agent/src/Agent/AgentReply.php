<?php

declare(strict_types=1);

namespace SalesAgent\Agent;

final class AgentReply
{
    public const OK = 'ok';
    public const BUSY = 'busy';
    public const CAPPED = 'capped';
    public const BUDGET = 'budget';
    public const REFUSAL = 'refusal';
    public const ERROR = 'error';

    /**
     * @param list<string> $toolsUsed
     */
    public function __construct(
        public readonly string $text,
        public readonly string $status = self::OK,
        public readonly array $toolsUsed = [],
    ) {
    }

    public function ok(): bool
    {
        return $this->status === self::OK;
    }
}
