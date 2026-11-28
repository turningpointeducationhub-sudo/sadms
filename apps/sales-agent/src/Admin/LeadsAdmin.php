<?php

declare(strict_types=1);

namespace SalesAgent\Admin;

use SalesAgent\Agent\Messages;
use SalesAgent\Clock;
use SalesAgent\Config;
use SalesAgent\Storage\ConversationStore;
use SalesAgent\Storage\LeadStore;
use SalesAgent\Storage\RateLimiter;
use SalesAgent\Storage\UsageStore;

/**
 * Read-only leads page behind HTTP Basic auth: lead list, conversation transcripts, CSV download and
 * daily API usage. Disabled until ADMIN_USER and ADMIN_PASSWORD_HASH are set.
 */
final class LeadsAdmin
{
    public function __construct(
        private readonly Config $config,
        private readonly LeadStore $leads,
        private readonly ConversationStore $conversations,
        private readonly UsageStore $usage,
        private readonly RateLimiter $limiter,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param array{query: array<string, mixed>, user: ?string, password: ?string, ip: string} $request
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function handle(array $request): array
    {
        $headers = [
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'",
            'Referrer-Policy' => 'no-referrer',
        ];
        if ($this->config->adminUser === '' || $this->config->adminPasswordHash === '') {
            return ['status' => 404, 'headers' => $headers + ['Content-Type' => 'text/plain; charset=utf-8'], 'body' => 'Admin page is disabled. Set ADMIN_USER and ADMIN_PASSWORD_HASH.'];
        }
        $now = $this->clock->now()->getTimestamp();
        $failBucket = 'admin-fail:' . $request['ip'];
        if ($this->limiter->count($failBucket, 900, $now) >= 10) {
            return ['status' => 429, 'headers' => $headers + ['Content-Type' => 'text/plain; charset=utf-8'], 'body' => 'Too many failed sign-ins. Try again in 15 minutes.'];
        }
        if (!self::credentialsMatch($request['user'], $request['password'], $this->config->adminUser, $this->config->adminPasswordHash)) {
            if ($request['user'] !== null) {
                $this->limiter->hit($failBucket, 1000, 900, $now);
            }

            return [
                'status' => 401,
                'headers' => $headers + ['WWW-Authenticate' => 'Basic realm="SADMS leads", charset="UTF-8"', 'Content-Type' => 'text/plain; charset=utf-8'],
                'body' => 'Sign in required.',
            ];
        }

        $query = $request['query'];
        if (($query['export'] ?? '') === 'csv') {
            return [
                'status' => 200,
                'headers' => $headers + [
                    'Content-Type' => 'text/csv; charset=utf-8',
                    'Content-Disposition' => 'attachment; filename="sadms-leads-' . gmdate('Y-m-d') . '.csv"',
                ],
                'body' => $this->csv(),
            ];
        }
        if (is_string($query['view'] ?? null) && preg_match('/^(web|wa|cli)_[A-Za-z0-9]{1,64}$/', $query['view']) === 1) {
            return ['status' => 200, 'headers' => $headers + ['Content-Type' => 'text/html; charset=utf-8'], 'body' => $this->transcriptPage($query['view'])];
        }

        return ['status' => 200, 'headers' => $headers + ['Content-Type' => 'text/html; charset=utf-8'], 'body' => $this->listPage()];
    }

    public static function credentialsMatch(?string $user, ?string $password, string $expectedUser, string $hash): bool
    {
        if ($user === null || $password === null) {
            return false;
        }
        $userOk = hash_equals($expectedUser, $user);
        $passwordOk = password_verify($password, $hash);

        return $userOk && $passwordOk;
    }

    /** Neutralises spreadsheet formulas (=, +, -, @) so a lead's text can never run in Excel. */
    public static function csvCell(mixed $value): string
    {
        $text = (string) ($value ?? '');
        if ($text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $text = "'" . $text;
        }

        return '"' . str_replace('"', '""', $text) . '"';
    }

    private function csv(): string
    {
        $columns = ['created_at', 'name', 'phone', 'email', 'business_name', 'city', 'state', 'role', 'business_type', 'products',
            'salesmen_count', 'drivers_count', 'retailers_count', 'vehicles_count', 'current_system', 'pain_points', 'interest_level',
            'preferred_language', 'consent_to_contact', 'demo_requested', 'demo_preferred_time', 'demo_mode', 'handoff_requested',
            'handoff_reason', 'notes', 'channel', 'conversation_id'];
        $lines = [implode(',', array_map([self::class, 'csvCell'], $columns))];
        foreach ($this->leads->latest(1000) as $lead) {
            $lines[] = implode(',', array_map(static fn (string $c): string => self::csvCell($lead[$c] ?? ''), $columns));
        }

        return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    }

    private function listPage(): string
    {
        $rows = '';
        foreach ($this->leads->latest(200) as $lead) {
            $phone = (string) ($lead['phone'] ?? '');
            $phoneHtml = $phone !== ''
                ? sprintf('<a href="tel:%1$s">%1$s</a> · <a href="https://wa.me/%2$s" rel="noopener" target="_blank">WhatsApp</a>', self::e($phone), self::e(preg_replace('/\D/', '', $phone) ?? ''))
                : '';
            $team = trim(implode(' / ', array_filter([
                isset($lead['salesmen_count']) ? $lead['salesmen_count'] . ' salesmen' : '',
                isset($lead['drivers_count']) ? $lead['drivers_count'] . ' drivers' : '',
                isset($lead['retailers_count']) ? $lead['retailers_count'] . ' shops' : '',
            ])));
            $flags = [];
            if ((int) $lead['demo_requested'] === 1) {
                $flags[] = '<b>Demo:</b> ' . self::e((string) $lead['demo_preferred_time']) . ' (' . self::e((string) $lead['demo_mode']) . ')';
            }
            if ((int) $lead['handoff_requested'] === 1) {
                $flags[] = '<b>Call back' . (($lead['handoff_urgency'] ?? '') === 'high' ? ' (urgent)' : '') . ':</b> ' . self::e((string) $lead['handoff_reason']);
            }
            $rows .= sprintf(
                '<tr><td>%s</td><td>%s<br><small>%s</small></td><td>%s</td><td>%s<br><small>%s</small></td><td>%s</td><td>%s</td><td>%s</td><td><a href="?view=%s">Chat</a></td></tr>',
                self::e($this->localTime((string) $lead['created_at'])),
                self::e((string) ($lead['name'] ?? '')),
                self::e((string) ($lead['role'] ?? '')),
                $phoneHtml,
                self::e((string) ($lead['business_name'] ?? '')),
                self::e(trim(($lead['city'] ?? '') . ' ' . ($lead['products'] ?? ''))),
                self::e($team),
                self::e((string) ($lead['interest_level'] ?? '')) . ((int) ($lead['consent_to_contact'] ?? 0) === 1 ? '<br><small>OK to contact</small>' : ''),
                implode('<br>', $flags),
                self::e(rawurlencode((string) $lead['conversation_id'])),
            );
        }
        $usageRows = '';
        foreach ($this->usage->recent(7) as $day) {
            $usageRows .= sprintf(
                '<tr><td>%s</td><td>%d</td><td>%d</td><td>%d</td><td>%d</td><td>%d</td></tr>',
                self::e((string) $day['day']), $day['api_calls'], $day['input_tokens'], $day['cache_read_tokens'], $day['cache_write_tokens'], $day['output_tokens'],
            );
        }

        return self::page('SADMS leads', <<<HTML
            <h1>SADMS leads</h1>
            <p><a href="?export=csv">Download CSV</a> · newest first · times in India time</p>
            <table><thead><tr><th>When</th><th>Name</th><th>Mobile</th><th>Business</th><th>Team</th><th>Interest</th><th>Next step</th><th></th></tr></thead>
            <tbody>{$rows}</tbody></table>
            <h2>AI usage, last 7 days</h2>
            <table><thead><tr><th>Day</th><th>API calls</th><th>Input tokens</th><th>Cached reads</th><th>Cache writes</th><th>Output tokens</th></tr></thead>
            <tbody>{$usageRows}</tbody></table>
            HTML);
    }

    private function transcriptPage(string $conversationId): string
    {
        $conversation = $this->conversations->find($conversationId);
        if ($conversation === null) {
            return self::page('Not found', '<p>Conversation not found (it may have been purged).</p><p><a href="?">Back</a></p>');
        }
        $items = '';
        foreach (Messages::transcript($conversation['messages']) as $line) {
            $items .= sprintf('<div class="msg %s"><b>%s</b><p>%s</p></div>', self::e(str_replace(' ', '-', $line['role'])), self::e($line['role']), nl2br(self::e($line['text'])));
        }

        return self::page('Conversation', sprintf(
            '<p><a href="?">Back to leads</a></p><h1>Conversation</h1><p><small>%s · %s · started %s</small></p>%s',
            self::e((string) $conversation['channel']),
            self::e($conversationId),
            self::e($this->localTime((string) $conversation['created_at'])),
            $items,
        ));
    }

    private function localTime(string $utc): string
    {
        try {
            return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone($this->config->timezone))
                ->format('d M Y, H:i');
        } catch (\Exception) {
            return $utc;
        }
    }

    private static function page(string $title, string $body): string
    {
        $title = self::e($title);

        return <<<HTML
            <!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="robots" content="noindex"><title>{$title}</title>
            <style>
            body{font:14px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans Devanagari",sans-serif;margin:16px;color:#1f2933;background:#fff}
            table{border-collapse:collapse;width:100%;margin:8px 0 24px}th,td{border-bottom:1px solid #e4e7eb;padding:6px 8px;text-align:left;vertical-align:top}
            th{background:#f5f7fa}small{color:#616e7c}a{color:#0b6e4f}.msg{border-left:3px solid #cbd2d9;padding:4px 10px;margin:8px 0}
            .msg.visitor{border-color:#0b6e4f}.msg.assistant{border-color:#2563eb}.msg p{margin:2px 0;white-space:normal}
            @media (prefers-color-scheme: dark){body{background:#111827;color:#e5e7eb}th{background:#1f2937}td,th{border-color:#374151}a{color:#34d399}small{color:#9ca3af}}
            </style></head><body>{$body}</body></html>
            HTML;
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
