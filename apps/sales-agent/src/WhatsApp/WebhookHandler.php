<?php

declare(strict_types=1);

namespace SalesAgent\WhatsApp;

use SalesAgent\Agent\ConversationContext;
use SalesAgent\Agent\LeadValidator;
use SalesAgent\Agent\SalesAgent;
use SalesAgent\Clock;
use SalesAgent\Config;
use SalesAgent\Logger;
use SalesAgent\Storage\ConversationStore;
use SalesAgent\Storage\Database;
use SalesAgent\Storage\RateLimiter;

/**
 * Receives WhatsApp Cloud API webhooks: verifies Meta's signature, de-duplicates retries, queues each
 * message and lets the agent answer the queue.
 */
final class WebhookHandler
{
    private const TEXT_ONLY_REPLY = "Sorry, I can only read text messages. Please type your question about SADMS.\nमाफ करें, मैं सिर्फ टेक्स्ट मैसेज पढ़ सकता हूँ। कृपया अपना सवाल लिखकर भेजें।";

    public function __construct(
        private readonly Config $config,
        private readonly SalesAgent $agent,
        private readonly ConversationStore $conversations,
        private readonly Database $db,
        private readonly RateLimiter $limiter,
        private readonly WhatsAppSender $sender,
        private readonly Clock $clock,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Meta's one-time subscription check (GET with hub.mode, hub.verify_token, hub.challenge).
     *
     * @param array<string, mixed> $query
     * @return array{0: int, 1: string}
     */
    public function verify(array $query): array
    {
        $mode = (string) ($query['hub_mode'] ?? $query['hub.mode'] ?? '');
        $token = (string) ($query['hub_verify_token'] ?? $query['hub.verify_token'] ?? '');
        $challenge = (string) ($query['hub_challenge'] ?? $query['hub.challenge'] ?? '');
        if ($this->config->waVerifyToken === '' || $mode !== 'subscribe' || !hash_equals($this->config->waVerifyToken, $token)) {
            return [403, 'Forbidden'];
        }
        if (preg_match('/^[A-Za-z0-9_\-.]{1,128}$/', $challenge) !== 1) {
            return [400, 'Bad challenge'];
        }

        return [200, $challenge];
    }

    /**
     * Checks the X-Hub-Signature-256 header and extracts inbound messages.
     *
     * @return array{ok: bool, messages: list<array{id: string, from: string, type: string, text: string, timestamp: int}>}
     */
    public function parse(string $rawBody, ?string $signature): array
    {
        if ($this->config->waAppSecret === '' || $signature === null
            || !hash_equals('sha256=' . hash_hmac('sha256', $rawBody, $this->config->waAppSecret), $signature)) {
            return ['ok' => false, 'messages' => []];
        }
        $data = json_decode($rawBody, true);
        if (!is_array($data)) {
            return ['ok' => true, 'messages' => []];
        }
        $messages = [];
        foreach ($data['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];
                if (($value['metadata']['phone_number_id'] ?? $this->config->waPhoneNumberId) !== $this->config->waPhoneNumberId) {
                    continue;
                }
                foreach ($value['messages'] ?? [] as $message) {
                    $from = preg_replace('/\D/', '', (string) ($message['from'] ?? '')) ?? '';
                    $id = (string) ($message['id'] ?? '');
                    if ($from === '' || $id === '' || strlen($from) > 15) {
                        continue;
                    }
                    $type = (string) ($message['type'] ?? '');
                    $messages[] = [
                        'id' => substr($id, 0, 128),
                        'from' => $from,
                        'type' => $type,
                        'text' => self::extractText($message, $type),
                        'timestamp' => (int) ($message['timestamp'] ?? 0),
                    ];
                }
            }
        }

        return ['ok' => true, 'messages' => $messages];
    }

    /** @param array{id: string, from: string, type: string, text: string, timestamp: int} $message */
    public function process(array $message): void
    {
        $now = $this->clock->now()->getTimestamp();
        if (!$this->db->insertIgnore('sa_processed_messages', ['id' => $message['id'], 'created_at' => $now])) {
            return; // Meta retried a message we already handled.
        }
        if ($message['type'] === 'reaction') {
            return;
        }
        if ($message['timestamp'] > 0 && $message['timestamp'] < $now - 86400) {
            return; // Outside WhatsApp's 24-hour reply window.
        }
        $from = $message['from'];
        if ($message['text'] === '') {
            if ($this->limiter->hit('wa-nontext:' . $from, 1, 3600, $now)) {
                $this->sender->sendText($from, self::TEXT_ONLY_REPLY);
            }

            return;
        }
        if (!$this->limiter->hit('wa-hour:' . $from, $this->config->waPerHour, 3600, $now)
            || !$this->limiter->hit('wa-day:' . $from, $this->config->waPerDay, 86400, $now)) {
            $this->logger->info('whatsapp_rate_limited', ['from_hash' => substr(hash('sha256', $from), 0, 12)]);

            return;
        }

        $this->sender->markRead($message['id']);
        $conversationId = 'wa_' . $from;
        $this->conversations->addPending($conversationId, LeadValidator::text($message['text'], $this->config->maxMessageChars), $now);
        $ctx = new ConversationContext($conversationId, 'whatsapp', knownPhone: '+' . $from);

        // Answer the queue until it is empty. If another worker holds the conversation, it will.
        for ($i = 0; $i < 5; ++$i) {
            $reply = $this->agent->replyToQueued($ctx);
            if ($reply === null) {
                return;
            }
            $this->sender->sendText($from, $reply->text);
        }
    }

    /** @param array<string, mixed> $message */
    private static function extractText(array $message, string $type): string
    {
        $text = match ($type) {
            'text' => $message['text']['body'] ?? '',
            'button' => $message['button']['text'] ?? '',
            'interactive' => $message['interactive']['button_reply']['title']
                ?? $message['interactive']['list_reply']['title']
                ?? '',
            default => '',
        };

        return is_string($text) ? trim($text) : '';
    }
}
