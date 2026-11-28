<?php

declare(strict_types=1);

namespace SalesAgent;

/**
 * Which request features the configured model accepts. The default model (claude-opus-5-5) supports
 * all of them; these checks only matter if someone switches SALES_AGENT_MODEL to an older model.
 */
final class ModelCapabilities
{
    public function __construct(private readonly string $model)
    {
    }

    /** Adaptive thinking and output_config.effort (Claude 4.6 and later). */
    public function adaptiveThinking(): bool
    {
        return preg_match('/^claude-(fable|mythos)-/', $this->model) === 1
            || preg_match('/^claude-(opus|sonnet|haiku)-5/', $this->model) === 1
            || preg_match('/^claude-(opus|sonnet)-4-[6-9]/', $this->model) === 1;
    }

    /** {"role":"system"} messages inside the conversation. */
    public function midConversationSystemMessages(): bool
    {
        return preg_match('/^claude-(fable|mythos)-/', $this->model) === 1
            || in_array($this->model, ['claude-opus-5-5', 'claude-opus-5', 'claude-opus-4-8', 'claude-sonnet-5-5', 'claude-haiku-5-5'], true);
    }

    /** Server-side refusal fallbacks (fallbacks: "default"). */
    public function serverSideFallbacks(): bool
    {
        return preg_match('/^claude-(fable|mythos)-5/', $this->model) === 1
            || in_array($this->model, ['claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5'], true);
    }
}
