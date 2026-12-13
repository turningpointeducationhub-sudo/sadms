<?php

declare(strict_types=1);

use SalesAgent\App;
use SalesAgent\Claude\ClaudeApiException;
use SalesAgent\Claude\ClaudeClient;
use SalesAgent\Clock;
use SalesAgent\Config;
use SalesAgent\Logger;
use SalesAgent\Notify\HttpPoster;
use SalesAgent\WhatsApp\WhatsAppSender;

/** Scripted Messages API: each call returns the next response (array) or throws (exception). */
final class FakeClaude implements ClaudeClient
{
    /** @var list<array<string, mixed>> */
    public array $requests = [];

    /** @param list<array<string, mixed>|\Throwable|\Closure> $script */
    public function __construct(private array $script = [])
    {
    }

    /** @param array<string, mixed>|\Throwable|\Closure $next */
    public function push(array|\Throwable|\Closure $next): void
    {
        $this->script[] = $next;
    }

    public function createMessage(array $request): array
    {
        $this->requests[] = $request;
        if ($this->script === []) {
            return self::text('(fake default reply)');
        }
        $next = array_shift($this->script);
        if ($next instanceof \Closure) {
            $next = $next($request);
        }
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    /** @return array<string, mixed> */
    public static function text(string $text, string $signature = 'sig-text'): array
    {
        return [
            'id' => 'msg_' . bin2hex(random_bytes(4)),
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-opus-5-5',
            'content' => [
                ['type' => 'thinking', 'thinking' => '', 'signature' => $signature],
                ['type' => 'text', 'text' => $text],
            ],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 100, 'output_tokens' => 20, 'cache_read_input_tokens' => 9000, 'cache_creation_input_tokens' => 50],
        ];
    }

    /**
     * @param list<array{0: string, 1: array<string, mixed>}> $calls [name, input] pairs
     * @return array<string, mixed>
     */
    public static function tools(array $calls, string $signature = 'sig-tools'): array
    {
        $content = [['type' => 'thinking', 'thinking' => '', 'signature' => $signature]];
        foreach ($calls as $i => [$name, $input]) {
            $content[] = ['type' => 'tool_use', 'id' => 'toolu_' . $i . '_' . bin2hex(random_bytes(3)), 'name' => $name, 'input' => $input];
        }

        return [
            'id' => 'msg_' . bin2hex(random_bytes(4)),
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-opus-5-5',
            'content' => $content,
            'stop_reason' => 'tool_use',
            'usage' => ['input_tokens' => 120, 'output_tokens' => 40],
        ];
    }

    public static function bindingError(): ClaudeApiException
    {
        return new ClaudeApiException('messages.3.content.0: Invalid `signature` in `thinking` block. The block is bound to a different conversation.', 400);
    }
}

final class FixedClock implements Clock
{
    public function __construct(public \DateTimeImmutable $now)
    {
    }

    public static function at(string $time): self
    {
        return new self(new \DateTimeImmutable($time, new \DateTimeZone('Asia/Kolkata')));
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(string $modifier): void
    {
        $this->now = $this->now->modify($modifier);
    }
}

final class FakeHttp implements HttpPoster
{
    /** @var list<array{url: string, json: array<string, mixed>, headers: array<string, string>}> */
    public array $posts = [];

    public function __construct(public int $status = 200)
    {
    }

    public function postJson(string $url, array $json, array $headers = []): array
    {
        $this->posts[] = ['url' => $url, 'json' => $json, 'headers' => $headers];

        return ['status' => $this->status, 'body' => '{}'];
    }
}

final class CaptureSender implements WhatsAppSender
{
    /** @var list<array{to: string, body: string}> */
    public array $sent = [];

    /** @var list<string> */
    public array $read = [];

    public function sendText(string $to, string $body): bool
    {
        $this->sent[] = ['to' => $to, 'body' => $body];

        return true;
    }

    public function markRead(string $messageId): void
    {
        $this->read[] = $messageId;
    }
}

final class Harness
{
    /** @var list<array{to: string, subject: string, body: string, headers: string}> */
    public array $mails = [];

    public App $app;

    public function __construct(
        public FakeClaude $claude,
        public FixedClock $clock,
        public FakeHttp $http,
        public CaptureSender $sender,
        array $env,
    ) {
        $config = Config::fromArray($env + [
            'DB_DSN' => 'sqlite::memory:',
            'WEBSITE_URL' => 'https://sadms.example.in',
            'SALES_PHONE' => '+91 98000 00000',
            'SALES_WHATSAPP' => '919800000000',
            'SALES_EMAIL' => 'sales@example.in',
            'LEAD_NOTIFY_EMAIL' => 'owner@example.in',
            'MAIL_FROM' => 'bot@example.in',
            'ADMIN_URL' => 'https://sadms.example.in/admin.php',
            'WHATSAPP_VERIFY_TOKEN' => 'verify-me',
            'WHATSAPP_APP_SECRET' => 'app-secret',
            'WHATSAPP_ACCESS_TOKEN' => 'token',
            'WHATSAPP_PHONE_NUMBER_ID' => '1234567890',
        ], dirname(__DIR__));
        $mails = &$this->mails;
        $mailer = static function (string $to, string $subject, string $body, string $headers) use (&$mails): bool {
            $mails[] = ['to' => $to, 'subject' => $subject, 'body' => $body, 'headers' => $headers];

            return true;
        };
        $this->app = new App($config, $claude, $clock, $http, $mailer, $sender, logger: new Logger(null));
    }

    /** @param array<string, string|int> $env */
    public static function make(array $env = [], ?FakeClaude $claude = null, string $time = '2026-11-28 11:00:00'): self
    {
        return new self($claude ?? new FakeClaude(), FixedClock::at($time), new FakeHttp(), new CaptureSender(), $env);
    }

    public function ask(string $conversationId, string $text, string $channel = 'web'): \SalesAgent\Agent\AgentReply
    {
        return $this->app->agent->reply(new \SalesAgent\Agent\ConversationContext($conversationId, $channel), $text);
    }

    /** @return list<array<string, mixed>> */
    public function storedMessages(string $conversationId): array
    {
        return $this->app->conversations->find($conversationId)['messages'] ?? [];
    }
}
