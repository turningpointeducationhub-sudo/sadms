<?php

declare(strict_types=1);

namespace SalesAgent\WhatsApp;

use SalesAgent\Config;
use SalesAgent\Logger;
use SalesAgent\Notify\HttpPoster;

/**
 * Sends replies through the WhatsApp Business Cloud API (graph.facebook.com).
 */
final class GraphApiSender implements WhatsAppSender
{
    public function __construct(
        private readonly Config $config,
        private readonly HttpPoster $http,
        private readonly Logger $logger,
    ) {
    }

    public function sendText(string $to, string $body): bool
    {
        foreach (MessageFormatter::split(MessageFormatter::forWhatsApp($body)) as $part) {
            $result = $this->http->postJson($this->url(), [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $to,
                'type' => 'text',
                'text' => ['preview_url' => false, 'body' => $part],
            ], $this->headers());
            if ($result['status'] < 200 || $result['status'] >= 300) {
                $this->logger->error('whatsapp_send_failed', ['status' => $result['status'], 'body' => mb_substr($result['body'], 0, 300)]);

                return false;
            }
        }

        return true;
    }

    public function markRead(string $messageId): void
    {
        $payload = ['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $messageId];
        $result = $this->http->postJson($this->url(), $payload + ['typing_indicator' => ['type' => 'text']], $this->headers());
        if ($result['status'] < 200 || $result['status'] >= 300) {
            // Older API versions reject the typing indicator; a plain read receipt still helps.
            $this->http->postJson($this->url(), $payload, $this->headers());
        }
    }

    private function url(): string
    {
        return sprintf(
            'https://graph.facebook.com/%s/%s/messages',
            rawurlencode($this->config->waGraphVersion),
            rawurlencode($this->config->waPhoneNumberId),
        );
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['Authorization' => 'Bearer ' . $this->config->waAccessToken];
    }
}
