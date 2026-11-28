<?php

declare(strict_types=1);

namespace SalesAgent;

use SalesAgent\Admin\LeadsAdmin;
use SalesAgent\Agent\SalesAgent;
use SalesAgent\Agent\Tools;
use SalesAgent\Claude\AnthropicSdkClient;
use SalesAgent\Claude\ClaudeClient;
use SalesAgent\Claude\DemoClaudeClient;
use SalesAgent\Http\ChatController;
use SalesAgent\Notify\GuzzlePoster;
use SalesAgent\Notify\HttpPoster;
use SalesAgent\Notify\Notifier;
use SalesAgent\Storage\ConversationStore;
use SalesAgent\Storage\Database;
use SalesAgent\Storage\LeadStore;
use SalesAgent\Storage\RateLimiter;
use SalesAgent\Storage\UsageStore;
use SalesAgent\WhatsApp\GraphApiSender;
use SalesAgent\WhatsApp\WebhookHandler;
use SalesAgent\WhatsApp\WhatsAppSender;

/**
 * Builds every service from the configuration. Tests pass fakes for the outside world (Claude,
 * HTTP, mail, WhatsApp, clock).
 */
final class App
{
    public readonly Database $db;
    public readonly Pricing $pricing;
    public readonly LeadStore $leads;
    public readonly ConversationStore $conversations;
    public readonly UsageStore $usage;
    public readonly RateLimiter $limiter;
    public readonly Notifier $notifier;
    public readonly SalesAgent $agent;
    public readonly ChatController $chat;
    public readonly LeadsAdmin $admin;
    public readonly WebhookHandler $whatsapp;
    public readonly PromptBuilder $prompts;

    public function __construct(
        public readonly Config $config,
        ?ClaudeClient $claude = null,
        ?Clock $clock = null,
        ?HttpPoster $http = null,
        ?\Closure $mailer = null,
        ?WhatsAppSender $whatsAppSender = null,
        ?Database $db = null,
        ?Logger $logger = null,
    ) {
        $clock ??= new SystemClock($config->timezone);
        $logger ??= new Logger($config->storageDir() . '/logs');
        $http ??= new GuzzlePoster();
        $this->db = $db ?? Database::connect($config->dbDsn, $config->dbUser, $config->dbPassword);
        $this->pricing = Pricing::fromFile($config->appRoot . '/pricing.json');
        $this->leads = new LeadStore($this->db);
        $this->conversations = new ConversationStore($this->db);
        $this->usage = new UsageStore($this->db);
        $this->limiter = new RateLimiter($this->db);
        $this->notifier = new Notifier($config, $logger, $http, $mailer);
        $this->prompts = new PromptBuilder($config, $this->pricing, $config->appRoot . '/prompts', $config->appRoot . '/knowledge');

        $claude ??= self::claudeClient($config);
        $tools = new Tools($config, $this->leads, $this->pricing, $this->notifier, $clock, $logger);
        $this->agent = new SalesAgent($config, $claude, $this->prompts, $tools, $this->conversations, $this->usage, $clock, $logger);
        $this->chat = new ChatController($config, $this->agent, $this->limiter, $clock, $logger);
        $this->admin = new LeadsAdmin($config, $this->leads, $this->conversations, $this->usage, $this->limiter, $clock);
        $this->whatsapp = new WebhookHandler(
            $config,
            $this->agent,
            $this->conversations,
            $this->db,
            $this->limiter,
            $whatsAppSender ?? new GraphApiSender($config, $http, $logger),
            $clock,
            $logger,
        );
    }

    /** Loads .env from the app root and builds the app for a web request or a CLI script. */
    public static function boot(?string $appRoot = null): self
    {
        $appRoot ??= dirname(__DIR__);
        Env::load($appRoot . '/.env');
        $config = Config::fromEnvironment($appRoot);
        date_default_timezone_set($config->timezone);

        return new self($config);
    }

    private static function claudeClient(Config $config): ClaudeClient
    {
        if ($config->demoMode) {
            return new DemoClaudeClient();
        }
        if ($config->apiKey === '') {
            throw new \RuntimeException('ANTHROPIC_API_KEY is not set. Add it to .env, or set SALES_AGENT_DEMO_MODE=1 to try the site without AI.');
        }

        return AnthropicSdkClient::create($config->apiKey, $config->apiTimeout, $config->apiMaxRetries);
    }
}
