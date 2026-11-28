<?php

declare(strict_types=1);

namespace SalesAgent\Agent;

use SalesAgent\Claude\ClaudeApiException;
use SalesAgent\Claude\ClaudeClient;
use SalesAgent\Clock;
use SalesAgent\Config;
use SalesAgent\Logger;
use SalesAgent\ModelCapabilities;
use SalesAgent\PromptBuilder;
use SalesAgent\Storage\ConversationStore;
use SalesAgent\Storage\UsageStore;

/**
 * The SADMS sales agent: one visitor message in, one reply out, with tool calls in between.
 *
 * History rules that matter for cost and correctness:
 * - The stored history is the exact API history, appended to and never edited, with thinking blocks
 *   replayed verbatim. That keeps the prompt cache warm and earlier thinking valid.
 * - The system prompt and tools are fixed per prompt version. When they change (new prices, edited
 *   knowledge), earlier thinking blocks are dropped once instead of editing the past.
 * - Server notes (date, channel) are appended as system messages after the visitor's message, never
 *   written into the top-level system prompt.
 */
final class SalesAgent
{
    private ModelCapabilities $caps;

    public function __construct(
        private readonly Config $config,
        private readonly ClaudeClient $claude,
        private readonly PromptBuilder $prompts,
        private readonly Tools $tools,
        private readonly ConversationStore $conversations,
        private readonly UsageStore $usage,
        private readonly Clock $clock,
        private readonly Logger $logger,
    ) {
        $this->caps = new ModelCapabilities($config->model);
    }

    /** Website and console: answer one message. */
    public function reply(ConversationContext $ctx, string $userText): AgentReply
    {
        $now = $this->clock->now();
        $prompt = $this->prompts->build($now, Tools::definitions());
        $conversation = $this->conversations->findOrCreate($ctx->conversationId, $ctx->channel, $prompt['version'], $this->storeContext($ctx));
        if ($conversation['user_turns'] >= $this->config->maxTurnsPerConversation) {
            return new AgentReply($this->fixedText('capped'), AgentReply::CAPPED);
        }
        if (!$this->conversations->acquire($ctx->conversationId, $now->getTimestamp())) {
            return new AgentReply($this->fixedText('busy'), AgentReply::BUSY);
        }
        try {
            $conversation = $this->conversations->find($ctx->conversationId) ?? $conversation;

            return $this->runTurn($conversation, $ctx, $userText, $prompt, $now);
        } finally {
            $this->conversations->release($ctx->conversationId);
        }
    }

    /**
     * WhatsApp: answer everything queued for this conversation as one turn (people often send several
     * short messages in a row). Returns null when the queue is empty or another worker holds the
     * conversation; that worker drains the queue before it stops.
     */
    public function replyToQueued(ConversationContext $ctx): ?AgentReply
    {
        $now = $this->clock->now();
        $prompt = $this->prompts->build($now, Tools::definitions());
        $conversation = $this->conversations->findOrCreate($ctx->conversationId, $ctx->channel, $prompt['version'], $this->storeContext($ctx));
        if (!$this->conversations->acquire($ctx->conversationId, $now->getTimestamp())) {
            return null;
        }
        try {
            $texts = $this->conversations->takePending($ctx->conversationId);
            if ($texts === []) {
                return null;
            }
            $conversation = $this->conversations->find($ctx->conversationId) ?? $conversation;
            if ($conversation['user_turns'] >= $this->config->maxTurnsPerConversation) {
                return new AgentReply($this->fixedText('capped'), AgentReply::CAPPED);
            }

            return $this->runTurn($conversation, $ctx, implode("\n", $texts), $prompt, $now);
        } finally {
            $this->conversations->release($ctx->conversationId);
        }
    }

    /**
     * @param array<string, mixed> $conversation
     * @param array{text: string, version: string} $prompt
     */
    private function runTurn(array $conversation, ConversationContext $ctx, string $userText, array $prompt, \DateTimeImmutable $now): AgentReply
    {
        $day = $now->format('Y-m-d');
        /** @var list<array<string, mixed>> $messages */
        $messages = $conversation['messages'];
        if ($messages !== [] && $conversation['prompt_version'] !== $prompt['version']) {
            $messages = Messages::stripThinking($messages);
            $this->logger->info('prompt_version_changed', ['conversation' => $ctx->conversationId, 'from' => $conversation['prompt_version'], 'to' => $prompt['version']]);
        }

        $isFirstTurn = $messages === [];
        $lastNoteDate = $conversation['last_note_date'] ?? null;
        $note = $this->serverNote($ctx, $isFirstTurn, is_string($lastNoteDate) ? $lastNoteDate : null, $now);
        $systemMessages = $this->caps->midConversationSystemMessages();

        $userContent = [['type' => 'text', 'text' => $userText]];
        if ($note !== null && !$systemMessages) {
            array_unshift($userContent, ['type' => 'text', 'text' => "[Note from our server, not written by the visitor]\n" . $note]);
        }
        $messages[] = ['role' => 'user', 'content' => $userContent];
        if ($note !== null) {
            if ($systemMessages) {
                $messages[] = ['role' => 'system', 'content' => $note];
            }
            $lastNoteDate = $day;
        }

        $usage = ['input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0];
        $toolsUsed = [];
        $finalText = '';
        $status = AgentReply::OK;
        $assistantAppended = false;
        $recoveredThinking = false;
        $round = 0;

        while (true) {
            ++$round;
            if ($round > $this->config->maxToolRounds + 1) {
                // tool_choice "none" should already have produced text; never loop forever.
                $this->logger->error('tool_rounds_exceeded', ['conversation' => $ctx->conversationId]);
                $finalText = $this->fixedText('error');
                $messages[] = self::assistantText($finalText);
                $status = AgentReply::ERROR;
                break;
            }
            if (!$this->usage->tryReserveCall($day, $this->config->dailyApiCallCap)) {
                $this->logger->error('daily_api_cap_reached', ['day' => $day, 'cap' => $this->config->dailyApiCallCap]);
                if (!$assistantAppended) {
                    return new AgentReply($this->fixedText('budget'), AgentReply::BUDGET);
                }
                $finalText = $this->fixedText('budget');
                $messages[] = self::assistantText($finalText);
                $status = AgentReply::BUDGET;
                break;
            }

            $request = $this->buildRequest($prompt['text'], $messages, $ctx, $round >= $this->config->maxToolRounds);
            try {
                $response = $this->claude->createMessage($request);
            } catch (ClaudeApiException $e) {
                if ($e->isThinkingBindingError() && !$recoveredThinking) {
                    $recoveredThinking = true;
                    $messages = Messages::stripThinking($messages);
                    $this->logger->info('thinking_dropped_after_binding_error', ['conversation' => $ctx->conversationId]);
                    --$round;
                    continue;
                }
                $this->logger->error('claude_api_error', ['conversation' => $ctx->conversationId, 'status' => $e->status, 'error' => mb_substr($e->getMessage(), 0, 500)]);
                if (!$assistantAppended) {
                    return new AgentReply($this->fixedText('error'), AgentReply::ERROR);
                }
                $finalText = $this->fixedText('error');
                $messages[] = self::assistantText($finalText);
                $status = AgentReply::ERROR;
                break;
            }

            self::addUsage($usage, is_array($response['usage'] ?? null) ? $response['usage'] : []);
            $stop = (string) ($response['stop_reason'] ?? '');
            $content = Messages::normalizeContent($response['content'] ?? []);
            $toolUses = Messages::toolUses($content);

            if ($stop === 'refusal') {
                $this->logger->info('refusal', ['conversation' => $ctx->conversationId, 'category' => $response['stop_details']['category'] ?? null]);
                $finalText = $this->fixedText('refusal');
                $messages[] = self::assistantText($finalText);
                $status = AgentReply::REFUSAL;
                break;
            }
            if ($stop === 'max_tokens' && ($toolUses !== [] || Messages::text($content) === '')) {
                $this->logger->error('max_tokens_reached', ['conversation' => $ctx->conversationId]);
                $finalText = $this->fixedText('error');
                $messages[] = self::assistantText($finalText);
                $status = AgentReply::ERROR;
                break;
            }

            $messages[] = ['role' => 'assistant', 'content' => $content];
            $assistantAppended = true;

            if ($stop === 'tool_use' && $toolUses !== []) {
                $results = [];
                foreach ($toolUses as $use) {
                    [$output, $isError] = $this->tools->execute(
                        (string) ($use['name'] ?? ''),
                        is_array($use['input'] ?? null) ? $use['input'] : [],
                        $ctx,
                    );
                    $toolsUsed[] = (string) ($use['name'] ?? '');
                    $result = ['type' => 'tool_result', 'tool_use_id' => (string) ($use['id'] ?? ''), 'content' => $output];
                    if ($isError) {
                        $result['is_error'] = true;
                    }
                    $results[] = $result;
                }
                // All results for one assistant turn go back in a single user message.
                $messages[] = ['role' => 'user', 'content' => $results];
                continue;
            }

            $finalText = Messages::text($content);
            break;
        }

        if ($finalText === '') {
            $finalText = $this->fixedText('empty');
        }
        $this->usage->addTokens($day, $usage);
        $this->conversations->save($ctx->conversationId, $messages, $prompt['version'], $conversation['user_turns'] + 1, is_string($lastNoteDate) ? $lastNoteDate : null, $usage);

        return new AgentReply($finalText, $status, $toolsUsed);
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @return array<string, mixed>
     */
    private function buildRequest(string $systemText, array $messages, ConversationContext $ctx, bool $forceText): array
    {
        $request = [
            'model' => $this->config->model,
            'max_tokens' => $this->config->maxTokens,
            // Breakpoint 1: the large, stable system prompt (tools render before it and share the cache).
            'system' => [['type' => 'text', 'text' => $systemText, 'cache_control' => ['type' => 'ephemeral']]],
            'tools' => Tools::definitions(),
            'messages' => Messages::forSend($messages),
            // Breakpoint 2: automatic caching of the growing conversation.
            'cache_control' => ['type' => 'ephemeral'],
            'metadata' => ['user_id' => substr(hash('sha256', $ctx->conversationId), 0, 32)],
        ];
        if ($this->caps->adaptiveThinking()) {
            $request['thinking'] = ['type' => 'adaptive'];
            $request['output_config'] = ['effort' => $this->config->effort];
        }
        if ($forceText) {
            $request['tool_choice'] = ['type' => 'none'];
        }
        if ($this->config->fallbacksEnabled && $this->caps->serverSideFallbacks()) {
            // If a safety classifier declines a benign sales question, the API retries on a fallback model.
            $request['fallbacks'] = 'default';
            $request['betas'] = ['server-side-fallback-2026-07-01'];
        }

        return $request;
    }

    private function serverNote(ConversationContext $ctx, bool $isFirstTurn, ?string $lastNoteDate, \DateTimeImmutable $now): ?string
    {
        $dateLine = 'Today is ' . $now->format('l, j F Y') . ' (India time).';
        if (!$isFirstTurn) {
            return $lastNoteDate === $now->format('Y-m-d') ? null : $dateLine;
        }
        $lines = [$dateLine];
        if ($ctx->channel === 'whatsapp') {
            $lines[] = 'Channel: WhatsApp.';
            if ($ctx->knownPhone !== null) {
                $lines[] = "We already have the visitor's WhatsApp number ({$ctx->knownPhone}), so don't ask for it; do ask whether the team may call them on it.";
            }
            $lines[] = 'Formatting for WhatsApp: plain text, *single asterisks* for bold if needed, no headings, tables or markdown links (write web addresses in full).';
            $lines[] = 'This is their first message: greet them briefly, say you are the AI assistant for SADMS, then help.';
        } elseif ($ctx->channel === 'web') {
            $lines[] = 'Channel: the chat widget on our website. The widget has already greeted the visitor and said you are an AI assistant, so do not introduce yourself again.';
            $page = self::safePagePath($ctx->pageUrl, $this->config->allowedOrigins);
            if ($page !== null) {
                $lines[] = "They opened the chat on this page of our site: {$page}";
            }
            $lines[] = 'Formatting: plain text; **bold** sparingly and short "- " lists are fine; no headings or tables.';
        } else {
            $lines[] = 'Channel: internal test console used by our own team.';
        }

        return implode("\n", $lines);
    }

    /**
     * Only a path on our own site, with no query string, reaches the model: the page URL comes from
     * the browser and could be anything.
     *
     * @param list<string> $allowedOrigins
     */
    private static function safePagePath(?string $url, array $allowedOrigins): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }
        $origin = \SalesAgent\Config::originOf($url);
        if ($origin === null || !in_array($origin, $allowedOrigins, true)) {
            return null;
        }
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '/');
        $fragment = (string) (parse_url($url, PHP_URL_FRAGMENT) ?? '');
        $value = $path . ($fragment !== '' ? '#' . $fragment : '');
        if (preg_match('/^[A-Za-z0-9\/_\-.#]{1,120}$/', $value) !== 1) {
            return null;
        }

        return $value;
    }

    private function fixedText(string $key): string
    {
        $contact = $this->contactLine();

        return match ($key) {
            'busy' => 'I am still answering your previous message. Please wait a moment.',
            'capped' => "This chat has become very long. To continue, please talk to our team directly: {$contact}",
            'budget' => "Our assistant is busy right now. Please talk to our team directly: {$contact}",
            'refusal' => "Sorry, I can't help with that here. For anything about SADMS, our team is happy to help: {$contact}",
            'empty' => 'Could you tell me a little more about your business, so I can help?',
            default => "Sorry, I couldn't reply just now. Please try again in a minute, or talk to our team: {$contact}",
        };
    }

    private function contactLine(): string
    {
        $parts = [];
        if ($this->config->salesPhone !== '') {
            $parts[] = 'call ' . $this->config->salesPhone;
        }
        if ($this->config->salesWhatsapp !== '') {
            $parts[] = 'WhatsApp https://wa.me/' . $this->config->salesWhatsapp;
        }
        if ($this->config->salesEmail !== '') {
            $parts[] = 'e-mail ' . $this->config->salesEmail;
        }

        return $parts !== [] ? implode(', ', $parts) . '.' : 'leave your mobile number here and we will call you.';
    }

    /** @return array{client_ip?: string, page_url?: string, external_user?: string} */
    private function storeContext(ConversationContext $ctx): array
    {
        return array_filter([
            'client_ip' => $ctx->clientIp,
            'page_url' => $ctx->pageUrl,
            'external_user' => $ctx->channel === 'whatsapp' ? $ctx->knownPhone : null,
        ], static fn (?string $v): bool => $v !== null && $v !== '');
    }

    /** @return array{role: string, content: list<array<string, string>>} */
    private static function assistantText(string $text): array
    {
        return ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => $text]]];
    }

    /**
     * @param array{input: int, output: int, cache_read: int, cache_write: int} $totals
     * @param array<string, mixed> $usage
     */
    private static function addUsage(array &$totals, array $usage): void
    {
        $totals['input'] += (int) ($usage['input_tokens'] ?? 0);
        $totals['output'] += (int) ($usage['output_tokens'] ?? 0);
        $totals['cache_read'] += (int) ($usage['cache_read_input_tokens'] ?? 0);
        $totals['cache_write'] += (int) ($usage['cache_creation_input_tokens'] ?? 0);
    }
}
