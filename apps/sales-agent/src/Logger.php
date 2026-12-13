<?php

declare(strict_types=1);

namespace SalesAgent;

/**
 * JSON-lines log in storage/logs. Logs events and errors only, never API keys or full chat text.
 */
final class Logger
{
    public function __construct(private readonly ?string $dir)
    {
    }

    /** @param array<string, mixed> $context */
    public function info(string $event, array $context = []): void
    {
        $this->write('info', $event, $context);
    }

    /** @param array<string, mixed> $context */
    public function error(string $event, array $context = []): void
    {
        $this->write('error', $event, $context);
    }

    /** @param array<string, mixed> $context */
    private function write(string $level, string $event, array $context): void
    {
        if ($this->dir === null) {
            return;
        }
        try {
            if (!is_dir($this->dir)) {
                @mkdir($this->dir, 0700, true);
            }
            $line = json_encode(
                ['t' => gmdate('c'), 'level' => $level, 'event' => $event] + $context,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR,
            );
            @file_put_contents($this->dir . '/agent-' . gmdate('Y-m') . '.log', $line . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            // Logging must never break a chat.
        }
    }
}
