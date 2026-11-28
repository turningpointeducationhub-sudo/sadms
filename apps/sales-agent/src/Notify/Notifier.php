<?php

declare(strict_types=1);

namespace SalesAgent\Notify;

use SalesAgent\Config;
use SalesAgent\Logger;

/**
 * Tells the sales team about new leads, demo requests and handoffs: by e-mail and, optionally, by a
 * JSON webhook (Google Apps Script for a Sheet, Zapier, Make, Slack...). Best effort: a failed alert
 * is logged and never breaks the chat.
 */
final class Notifier
{
    public const NEW_LEAD = 'new_lead';
    public const DEMO_REQUEST = 'demo_request';
    public const HANDOFF = 'handoff';

    /** @var \Closure(string, string, string, string): bool */
    private \Closure $mailer;

    /**
     * @param (\Closure(string, string, string, string): bool)|null $mailer (to, subject, body, headers)
     */
    public function __construct(
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly ?HttpPoster $http = null,
        ?\Closure $mailer = null,
    ) {
        $this->mailer = $mailer ?? static fn (string $to, string $subject, string $body, string $headers): bool => mail($to, $subject, $body, $headers);
    }

    /**
     * @param array<string, mixed> $lead
     * @param array<string, mixed> $extra
     */
    public function leadEvent(string $event, array $lead, array $extra = []): void
    {
        $subject = $this->subject($event, $lead, $extra);
        $body = $this->body($event, $lead, $extra);

        if ($this->config->notifyEmail !== '') {
            try {
                $from = $this->config->mailFrom !== '' ? $this->config->mailFrom : 'no-reply@' . ($this->hostOfWebsite() ?? 'localhost');
                $headers = implode("\r\n", [
                    'From: ' . self::headerSafe($from),
                    'MIME-Version: 1.0',
                    'Content-Type: text/plain; charset=UTF-8',
                    'Content-Transfer-Encoding: 8bit',
                ]);
                $sent = ($this->mailer)(
                    self::headerSafe($this->config->notifyEmail),
                    mb_encode_mimeheader(self::headerSafe($subject), 'UTF-8'),
                    $body,
                    $headers,
                );
                if (!$sent) {
                    $this->logger->error('notify_email_failed', ['event' => $event]);
                }
            } catch (\Throwable $e) {
                $this->logger->error('notify_email_error', ['event' => $event, 'error' => $e->getMessage()]);
            }
        }

        if ($this->config->leadWebhookUrl !== '' && $this->http !== null) {
            $payload = ['event' => $event, 'subject' => $subject, 'lead' => self::publicLead($lead), 'extra' => $extra, 'sent_at' => gmdate('c')];
            $result = $this->http->postJson($this->config->leadWebhookUrl, $payload);
            if ($result['status'] < 200 || $result['status'] >= 300) {
                $this->logger->error('notify_webhook_failed', ['event' => $event, 'status' => $result['status']]);
            }
        }
    }

    /**
     * @param array<string, mixed> $lead
     * @param array<string, mixed> $extra
     */
    private function subject(string $event, array $lead, array $extra): string
    {
        $who = trim(implode(', ', array_filter([
            (string) ($lead['name'] ?? ''),
            (string) ($lead['business_name'] ?? ''),
            (string) ($lead['city'] ?? ''),
        ])));
        $who = $who !== '' ? $who : 'unnamed visitor';

        return match ($event) {
            self::DEMO_REQUEST => "[SADMS] Demo request: {$who}",
            self::HANDOFF => '[SADMS] ' . (($extra['urgency'] ?? '') === 'high' ? 'URGENT ' : '') . "Call back: {$who}",
            default => "[SADMS] New lead: {$who}",
        };
    }

    /**
     * @param array<string, mixed> $lead
     * @param array<string, mixed> $extra
     */
    private function body(string $event, array $lead, array $extra): string
    {
        $lines = [];
        $lines[] = match ($event) {
            self::DEMO_REQUEST => 'A visitor asked for a SADMS demo. Confirm the slot by phone or WhatsApp.',
            self::HANDOFF => 'The AI assistant handed this conversation to a person. Please contact the visitor.',
            default => 'The AI assistant captured a new lead.',
        };
        $lines[] = '';
        foreach ($extra as $key => $value) {
            if (is_scalar($value) && (string) $value !== '') {
                $lines[] = str_pad(ucfirst(str_replace('_', ' ', (string) $key)) . ':', 22) . $value;
            }
        }
        $labels = [
            'name' => 'Name', 'phone' => 'Mobile', 'email' => 'E-mail', 'business_name' => 'Business',
            'city' => 'City', 'state' => 'State', 'role' => 'Role', 'business_type' => 'Type',
            'products' => 'Products', 'salesmen_count' => 'Salesmen', 'drivers_count' => 'Drivers',
            'retailers_count' => 'Shops', 'vehicles_count' => 'Vehicles', 'current_system' => 'Works with today',
            'pain_points' => 'Pain points', 'interest_level' => 'Interest', 'preferred_language' => 'Language',
            'consent_to_contact' => 'OK to contact', 'notes' => 'Notes', 'channel' => 'Channel',
        ];
        foreach ($labels as $key => $label) {
            $value = $lead[$key] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if ($key === 'consent_to_contact') {
                $value = (int) $value === 1 ? 'yes' : 'no';
            }
            $lines[] = str_pad($label . ':', 22) . $value;
        }
        if (!empty($lead['phone'])) {
            $digits = preg_replace('/\D/', '', (string) $lead['phone']);
            $lines[] = str_pad('WhatsApp link:', 22) . 'https://wa.me/' . $digits;
        }
        if ($this->config->adminUrl !== '' && !empty($lead['conversation_id'])) {
            $lines[] = '';
            $lines[] = 'Conversation: ' . $this->config->adminUrl . '?view=' . rawurlencode((string) $lead['conversation_id']);
        }
        $lines[] = '';
        $lines[] = 'Sent by the SADMS AI sales assistant.';

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $lead
     * @return array<string, mixed>
     */
    private static function publicLead(array $lead): array
    {
        unset($lead['id']);

        return $lead;
    }

    private function hostOfWebsite(): ?string
    {
        $host = parse_url($this->config->websiteUrl, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : null;
    }

    private static function headerSafe(string $value): string
    {
        return trim(str_replace(["\r", "\n", "\0"], ' ', $value));
    }
}
