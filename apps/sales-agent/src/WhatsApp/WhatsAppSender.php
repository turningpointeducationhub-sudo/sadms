<?php

declare(strict_types=1);

namespace SalesAgent\WhatsApp;

interface WhatsAppSender
{
    /** Sends a text reply (split into several messages if long). Returns false if WhatsApp refused it. */
    public function sendText(string $to, string $body): bool;

    /** Marks the visitor's message as read and shows "typing…" while the reply is prepared. */
    public function markRead(string $messageId): void;
}
