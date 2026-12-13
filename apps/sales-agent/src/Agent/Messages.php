<?php

declare(strict_types=1);

namespace SalesAgent\Agent;

/**
 * Helpers for the stored Messages API history. The history is append-only and replayed verbatim,
 * which keeps the prompt cache warm and keeps earlier thinking blocks valid.
 */
final class Messages
{
    /**
     * Drops thinking blocks from every assistant turn: the one-time recovery when the system prompt or
     * tools changed (new knowledge files, new prices) or the API reports a changed history.
     *
     * @param list<array<string, mixed>> $messages
     * @return list<array<string, mixed>>
     */
    public static function stripThinking(array $messages): array
    {
        foreach ($messages as $i => $message) {
            if (($message['role'] ?? '') !== 'assistant' || !is_array($message['content'] ?? null)) {
                continue;
            }
            $kept = array_values(array_filter(
                $message['content'],
                static fn ($block): bool => !in_array($block['type'] ?? '', ['thinking', 'redacted_thinking'], true),
            ));
            $messages[$i]['content'] = $kept !== [] ? $kept : [['type' => 'text', 'text' => '…']];
        }

        return $messages;
    }

    /**
     * @param mixed $content
     * @return list<array<string, mixed>>
     */
    public static function normalizeContent(mixed $content): array
    {
        if (!is_array($content)) {
            return [];
        }
        $blocks = [];
        foreach ($content as $block) {
            if (is_array($block) && isset($block['type'])) {
                $blocks[] = $block;
            }
        }

        return $blocks;
    }

    /**
     * The history as it goes to the API: JSON decoding turned empty tool inputs ({}) into [], which
     * the API rejects, so those become objects again.
     *
     * @param list<array<string, mixed>> $messages
     * @return list<array<string, mixed>>
     */
    public static function forSend(array $messages): array
    {
        foreach ($messages as $i => $message) {
            if (!is_array($message['content'] ?? null)) {
                continue;
            }
            foreach ($message['content'] as $j => $block) {
                if (in_array($block['type'] ?? '', ['tool_use', 'server_tool_use'], true)
                    && (!isset($block['input']) || $block['input'] === [])) {
                    $messages[$i]['content'][$j]['input'] = new \stdClass();
                }
            }
        }

        return $messages;
    }

    /**
     * @param list<array<string, mixed>> $content
     * @return list<array<string, mixed>>
     */
    public static function toolUses(array $content): array
    {
        return array_values(array_filter($content, static fn (array $b): bool => ($b['type'] ?? '') === 'tool_use'));
    }

    /** @param list<array<string, mixed>> $content */
    public static function text(array $content): string
    {
        $parts = [];
        foreach ($content as $block) {
            if (($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null) && trim($block['text']) !== '') {
                $parts[] = trim($block['text']);
            }
        }

        return implode("\n\n", $parts);
    }

    /**
     * A readable transcript for the admin page: visitor and assistant text, tool calls named, no thinking.
     *
     * @param list<array<string, mixed>> $messages
     * @return list<array{role: string, text: string}>
     */
    public static function transcript(array $messages): array
    {
        $out = [];
        foreach ($messages as $message) {
            $role = (string) ($message['role'] ?? '');
            $content = $message['content'] ?? '';
            if ($role === 'system') {
                $out[] = ['role' => 'server note', 'text' => is_string($content) ? $content : ''];
                continue;
            }
            if (!is_array($content)) {
                continue;
            }
            foreach ($content as $block) {
                $type = $block['type'] ?? '';
                if ($type === 'text' && is_string($block['text'] ?? null)) {
                    $out[] = ['role' => $role === 'user' ? 'visitor' : 'assistant', 'text' => $block['text']];
                } elseif ($type === 'tool_use') {
                    $out[] = ['role' => 'tool call', 'text' => (string) ($block['name'] ?? '') . ' ' . json_encode($block['input'] ?? new \stdClass(), JSON_UNESCAPED_UNICODE)];
                } elseif ($type === 'tool_result') {
                    $out[] = ['role' => 'tool result', 'text' => is_string($block['content'] ?? null) ? $block['content'] : json_encode($block['content'] ?? '', JSON_UNESCAPED_UNICODE)];
                }
            }
        }

        return $out;
    }
}
