<?php

declare(strict_types=1);

namespace SalesAgent\Claude;

/**
 * Offline stand-in used when SALES_AGENT_DEMO_MODE=1: lets you click through the website and widget
 * without an API key. It never pretends to be the real assistant; every reply says it is demo mode.
 */
final class DemoClaudeClient implements ClaudeClient
{
    public function createMessage(array $request): array
    {
        $last = '';
        foreach (array_reverse($request['messages'] ?? []) as $message) {
            if (($message['role'] ?? '') !== 'user' || !is_array($message['content'] ?? null)) {
                continue;
            }
            foreach ($message['content'] as $block) {
                if (($block['type'] ?? '') === 'text') {
                    $last = (string) $block['text'];
                }
            }
            if ($last !== '') {
                break;
            }
        }

        $text = "Demo mode: no AI is connected yet, so this is a fixed reply.\n"
            . 'You wrote: "' . mb_substr($last, 0, 300) . "\"\n"
            . 'Add an Anthropic API key in .env and set SALES_AGENT_DEMO_MODE=0 to get real answers.';

        return [
            'id' => 'demo_' . bin2hex(random_bytes(6)),
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'demo',
            'content' => [['type' => 'text', 'text' => $text]],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 0, 'output_tokens' => 0],
        ];
    }
}
