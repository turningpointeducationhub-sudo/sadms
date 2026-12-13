<?php

declare(strict_types=1);

namespace SalesAgent;

/**
 * All settings, read once from the environment (or .env). Every key is documented in .env.example.
 */
final class Config
{
    /** @var list<string> */
    public readonly array $allowedOrigins;

    private function __construct(
        public readonly string $appRoot,
        // Claude API
        public readonly string $apiKey,
        public readonly string $model,
        public readonly string $effort,
        public readonly int $maxTokens,
        public readonly bool $fallbacksEnabled,
        public readonly float $apiTimeout,
        public readonly int $apiMaxRetries,
        public readonly int $maxToolRounds,
        public readonly bool $demoMode,
        // Storage
        public readonly string $dbDsn,
        public readonly string $dbUser,
        public readonly string $dbPassword,
        // Limits
        public readonly int $maxMessageChars,
        public readonly int $maxTurnsPerConversation,
        public readonly int $ipPerHour,
        public readonly int $ipPerDay,
        public readonly int $newConversationsPerIpPerDay,
        public readonly int $dailyApiCallCap,
        string $allowedOrigins,
        public readonly string $clientIpHeader,
        public readonly string $timezone,
        // Company (shown to visitors)
        public readonly string $companyName,
        public readonly string $agentName,
        public readonly string $websiteUrl,
        public readonly string $salesPhone,
        public readonly string $salesWhatsapp,
        public readonly string $salesEmail,
        public readonly string $demoUrl,
        public readonly string $serviceArea,
        public readonly string $supportHours,
        public readonly string $privacyUrl,
        // Notifications
        public readonly string $notifyEmail,
        public readonly string $mailFrom,
        public readonly string $leadWebhookUrl,
        public readonly string $adminUrl,
        // WhatsApp Cloud API
        public readonly string $waVerifyToken,
        public readonly string $waAppSecret,
        public readonly string $waAccessToken,
        public readonly string $waPhoneNumberId,
        public readonly string $waGraphVersion,
        public readonly int $waPerHour,
        public readonly int $waPerDay,
        // Admin page
        public readonly string $adminUser,
        public readonly string $adminPasswordHash,
    ) {
        $origins = [];
        foreach (array_filter(array_map('trim', explode(',', $allowedOrigins))) as $origin) {
            $origins[] = rtrim($origin, '/');
        }
        $site = self::originOf($websiteUrl);
        if ($site !== null) {
            $origins[] = $site;
        }
        $this->allowedOrigins = array_values(array_unique($origins));
    }

    public static function fromEnvironment(string $appRoot): self
    {
        $keys = [
            'ANTHROPIC_API_KEY', 'SALES_AGENT_MODEL', 'SALES_AGENT_EFFORT', 'SALES_AGENT_MAX_TOKENS',
            'SALES_AGENT_FALLBACKS', 'SALES_AGENT_API_TIMEOUT', 'SALES_AGENT_API_MAX_RETRIES',
            'SALES_AGENT_MAX_TOOL_ROUNDS', 'SALES_AGENT_DEMO_MODE', 'DB_DSN', 'DB_USER', 'DB_PASSWORD',
            'MAX_MESSAGE_CHARS', 'MAX_TURNS_PER_CONVERSATION', 'LIMIT_PER_IP_PER_HOUR', 'LIMIT_PER_IP_PER_DAY',
            'LIMIT_NEW_CHATS_PER_IP_PER_DAY', 'DAILY_API_CALL_CAP', 'ALLOWED_ORIGINS', 'CLIENT_IP_HEADER',
            'APP_TIMEZONE', 'COMPANY_NAME', 'AGENT_NAME', 'WEBSITE_URL', 'SALES_PHONE', 'SALES_WHATSAPP',
            'SALES_EMAIL', 'DEMO_URL', 'SERVICE_AREA', 'SUPPORT_HOURS', 'PRIVACY_URL', 'LEAD_NOTIFY_EMAIL',
            'MAIL_FROM', 'LEAD_WEBHOOK_URL', 'ADMIN_URL', 'WHATSAPP_VERIFY_TOKEN', 'WHATSAPP_APP_SECRET',
            'WHATSAPP_ACCESS_TOKEN', 'WHATSAPP_PHONE_NUMBER_ID', 'WHATSAPP_GRAPH_VERSION',
            'WHATSAPP_LIMIT_PER_HOUR', 'WHATSAPP_LIMIT_PER_DAY', 'ADMIN_USER', 'ADMIN_PASSWORD_HASH',
        ];
        $values = [];
        foreach ($keys as $key) {
            $value = Env::get($key);
            if ($value !== '') {
                $values[$key] = $value;
            }
        }

        return self::fromArray($values, $appRoot);
    }

    /**
     * @param array<string, string|int|float|bool> $v environment-style keys; anything missing gets its default
     */
    public static function fromArray(array $v, string $appRoot): self
    {
        $s = static fn (string $k, string $d = ''): string => trim((string) ($v[$k] ?? $d));
        $i = static fn (string $k, int $d): int => isset($v[$k]) && is_numeric($v[$k]) ? (int) $v[$k] : $d;
        $b = static fn (string $k, bool $d): bool => isset($v[$k])
            ? in_array(strtolower((string) $v[$k]), ['1', 'true', 'yes', 'on'], true)
            : $d;

        $dsn = $s('DB_DSN', 'sqlite:storage/sales-agent.sqlite');
        if (str_starts_with($dsn, 'sqlite:')) {
            $path = substr($dsn, 7);
            if ($path !== ':memory:' && $path !== '' && $path[0] !== '/') {
                $dsn = 'sqlite:' . rtrim($appRoot, '/') . '/' . $path;
            }
        }

        $effort = strtolower($s('SALES_AGENT_EFFORT', 'low'));
        if (!in_array($effort, ['low', 'medium', 'high', 'xhigh', 'max'], true)) {
            $effort = 'low';
        }

        return new self(
            appRoot: rtrim($appRoot, '/'),
            apiKey: $s('ANTHROPIC_API_KEY'),
            model: $s('SALES_AGENT_MODEL', 'claude-opus-5-5'),
            effort: $effort,
            maxTokens: max(1024, $i('SALES_AGENT_MAX_TOKENS', 16000)),
            fallbacksEnabled: strtolower($s('SALES_AGENT_FALLBACKS', 'default')) !== 'off',
            apiTimeout: (float) max(10, $i('SALES_AGENT_API_TIMEOUT', 60)),
            apiMaxRetries: max(0, $i('SALES_AGENT_API_MAX_RETRIES', 2)),
            maxToolRounds: max(1, $i('SALES_AGENT_MAX_TOOL_ROUNDS', 4)),
            demoMode: $b('SALES_AGENT_DEMO_MODE', false),
            dbDsn: $dsn,
            dbUser: $s('DB_USER'),
            dbPassword: $s('DB_PASSWORD'),
            maxMessageChars: max(100, $i('MAX_MESSAGE_CHARS', 1000)),
            maxTurnsPerConversation: max(5, $i('MAX_TURNS_PER_CONVERSATION', 40)),
            ipPerHour: max(1, $i('LIMIT_PER_IP_PER_HOUR', 30)),
            ipPerDay: max(1, $i('LIMIT_PER_IP_PER_DAY', 120)),
            newConversationsPerIpPerDay: max(1, $i('LIMIT_NEW_CHATS_PER_IP_PER_DAY', 20)),
            dailyApiCallCap: max(1, $i('DAILY_API_CALL_CAP', 1500)),
            allowedOrigins: $s('ALLOWED_ORIGINS'),
            clientIpHeader: $s('CLIENT_IP_HEADER'),
            timezone: $s('APP_TIMEZONE', 'Asia/Kolkata'),
            companyName: $s('COMPANY_NAME', 'Turning Point Infotech Pvt. Ltd.'),
            agentName: $s('AGENT_NAME', 'SADMS Sahayak'),
            websiteUrl: $s('WEBSITE_URL'),
            salesPhone: $s('SALES_PHONE'),
            salesWhatsapp: preg_replace('/\D/', '', $s('SALES_WHATSAPP')) ?? '',
            salesEmail: $s('SALES_EMAIL'),
            demoUrl: $s('DEMO_URL'),
            serviceArea: $s('SERVICE_AREA', 'in-person demos in Maharashtra; online demos anywhere in India'),
            supportHours: $s('SUPPORT_HOURS', 'Monday to Saturday, 10:00 to 19:00 IST'),
            privacyUrl: $s('PRIVACY_URL', 'privacy.php'),
            notifyEmail: $s('LEAD_NOTIFY_EMAIL'),
            mailFrom: $s('MAIL_FROM'),
            leadWebhookUrl: $s('LEAD_WEBHOOK_URL'),
            adminUrl: $s('ADMIN_URL'),
            waVerifyToken: $s('WHATSAPP_VERIFY_TOKEN'),
            waAppSecret: $s('WHATSAPP_APP_SECRET'),
            waAccessToken: $s('WHATSAPP_ACCESS_TOKEN'),
            waPhoneNumberId: $s('WHATSAPP_PHONE_NUMBER_ID'),
            waGraphVersion: $s('WHATSAPP_GRAPH_VERSION', 'v24.0'),
            waPerHour: max(1, $i('WHATSAPP_LIMIT_PER_HOUR', 30)),
            waPerDay: max(1, $i('WHATSAPP_LIMIT_PER_DAY', 150)),
            adminUser: $s('ADMIN_USER'),
            adminPasswordHash: $s('ADMIN_PASSWORD_HASH'),
        );
    }

    public function whatsappEnabled(): bool
    {
        return $this->waAppSecret !== '' && $this->waAccessToken !== ''
            && $this->waPhoneNumberId !== '' && $this->waVerifyToken !== '';
    }

    public function storageDir(): string
    {
        return $this->appRoot . '/storage';
    }

    public static function originOf(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $origin = strtolower($parts['scheme']) . '://' . strtolower($parts['host']);
        if (!empty($parts['port'])) {
            $origin .= ':' . $parts['port'];
        }

        return $origin;
    }
}
