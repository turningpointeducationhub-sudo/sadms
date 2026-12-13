<?php

declare(strict_types=1);

namespace SalesAgent\Agent;

/**
 * What the server knows about the person on the other side, independent of what they typed.
 */
final class ConversationContext
{
    public function __construct(
        public readonly string $conversationId,
        public readonly string $channel,
        public readonly ?string $knownPhone = null,
        public readonly ?string $profileName = null,
        public readonly ?string $pageUrl = null,
        public readonly ?string $clientIp = null,
    ) {
    }
}
