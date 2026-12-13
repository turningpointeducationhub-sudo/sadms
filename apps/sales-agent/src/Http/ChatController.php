<?php

declare(strict_types=1);

namespace SalesAgent\Http;

use SalesAgent\Agent\AgentReply;
use SalesAgent\Agent\ConversationContext;
use SalesAgent\Agent\LeadValidator;
use SalesAgent\Agent\SalesAgent;
use SalesAgent\Clock;
use SalesAgent\Config;
use SalesAgent\Logger;
use SalesAgent\Storage\RateLimiter;

/**
 * POST /chat.php from the website widget: {"conversation_id"?, "message", "page"?}.
 * Pure request -> response so it can be tested without a web server.
 */
final class ChatController
{
    public const MAX_BODY_BYTES = 8192;

    public function __construct(
        private readonly Config $config,
        private readonly SalesAgent $agent,
        private readonly RateLimiter $limiter,
        private readonly Clock $clock,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @param array{method: string, origin: ?string, ip: string, body: string} $request
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function handle(array $request): array
    {
        $headers = [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ];
        $origin = $request['origin'] !== null ? rtrim($request['origin'], '/') : null;
        if ($origin !== null && $origin !== '') {
            if (!in_array($origin, $this->config->allowedOrigins, true)) {
                return self::json(403, ['ok' => false, 'error' => 'This website is not allowed to use the chat.'], $headers);
            }
            $headers['Access-Control-Allow-Origin'] = $origin;
            $headers['Vary'] = 'Origin';
            $headers['Access-Control-Allow-Methods'] = 'POST, OPTIONS';
            $headers['Access-Control-Allow-Headers'] = 'Content-Type';
            $headers['Access-Control-Max-Age'] = '86400';
        }
        if ($request['method'] === 'OPTIONS') {
            return ['status' => 204, 'headers' => $headers, 'body' => ''];
        }
        if ($request['method'] !== 'POST') {
            return self::json(405, ['ok' => false, 'error' => 'Use POST.'], $headers);
        }
        if (strlen($request['body']) > self::MAX_BODY_BYTES) {
            return self::json(413, ['ok' => false, 'error' => 'Message too long.'], $headers);
        }
        $input = json_decode($request['body'], true);
        if (!is_array($input) || !is_string($input['message'] ?? null)) {
            return self::json(400, ['ok' => false, 'error' => 'Send JSON with a "message" string.'], $headers);
        }
        $message = LeadValidator::text($input['message'], PHP_INT_MAX);
        if ($message === '') {
            return self::json(400, ['ok' => false, 'error' => 'Please type a message.'], $headers);
        }
        if (mb_strlen($message) > $this->config->maxMessageChars) {
            return self::json(400, ['ok' => false, 'error' => sprintf('Please keep messages under %d characters.', $this->config->maxMessageChars)], $headers);
        }

        $now = $this->clock->now()->getTimestamp();
        $ip = $request['ip'] !== '' ? $request['ip'] : 'unknown';
        $conversationId = is_string($input['conversation_id'] ?? null) && preg_match('/^web_[a-f0-9]{32}$/', $input['conversation_id']) === 1
            ? $input['conversation_id']
            : null;
        if ($conversationId === null) {
            if (!$this->limiter->hit('ip-newchat:' . $ip, $this->config->newConversationsPerIpPerDay, 86400, $now)) {
                return self::json(429, ['ok' => false, 'error' => 'Too many new chats from your network today. Please try again tomorrow or contact us directly.'], $headers);
            }
            $conversationId = 'web_' . bin2hex(random_bytes(16));
        }
        if (!$this->limiter->hit('ip-hour:' . $ip, $this->config->ipPerHour, 3600, $now)
            || !$this->limiter->hit('ip-day:' . $ip, $this->config->ipPerDay, 86400, $now)) {
            return self::json(429, ['ok' => false, 'error' => 'You are sending messages very fast. Please wait a few minutes.'], $headers);
        }

        $page = is_string($input['page'] ?? null) ? mb_substr($input['page'], 0, 300) : null;
        $ctx = new ConversationContext($conversationId, 'web', pageUrl: $page, clientIp: $ip);
        try {
            $reply = $this->agent->reply($ctx, $message);
        } catch (\Throwable $e) {
            $this->logger->error('chat_failed', ['error' => $e->getMessage()]);
            $reply = new AgentReply('Sorry, something went wrong on our side. Please try again in a minute.', AgentReply::ERROR);
        }

        return self::json($reply->status === AgentReply::BUSY ? 409 : 200, [
            'ok' => $reply->ok(),
            'conversation_id' => $conversationId,
            'reply' => $reply->text,
            'status' => $reply->status,
        ], $headers);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function json(int $status, array $data, array $headers): array
    {
        return ['status' => $status, 'headers' => $headers, 'body' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}'];
    }
}
