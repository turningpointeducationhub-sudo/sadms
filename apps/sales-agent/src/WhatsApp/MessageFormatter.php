<?php

declare(strict_types=1);

namespace SalesAgent\WhatsApp;

final class MessageFormatter
{
    /** WhatsApp's own markup: *bold*, _italic_. Markdown headings and links are flattened. */
    public static function forWhatsApp(string $text): string
    {
        $text = preg_replace('/\*\*(.+?)\*\*/su', '*$1*', $text) ?? $text;
        $text = preg_replace('/__(.+?)__/su', '_$1_', $text) ?? $text;
        $text = preg_replace('/^\s{0,3}#{1,6}\s+/mu', '', $text) ?? $text;
        $text = preg_replace('/\[([^\]\n]+)\]\((https?:\/\/[^)\s]+)\)/u', '$1 ($2)', $text) ?? $text;

        return trim($text);
    }

    /**
     * WhatsApp text messages hold 4096 characters; long replies are split at paragraph breaks.
     *
     * @return list<string>
     */
    public static function split(string $text, int $limit = 4000): array
    {
        if (mb_strlen($text) <= $limit) {
            return [$text];
        }
        $parts = [];
        $current = '';
        foreach (preg_split("/\n{2,}/u", $text) ?: [$text] as $paragraph) {
            while (mb_strlen($paragraph) > $limit) {
                if ($current !== '') {
                    $parts[] = $current;
                    $current = '';
                }
                $parts[] = mb_substr($paragraph, 0, $limit);
                $paragraph = mb_substr($paragraph, $limit);
            }
            $candidate = $current === '' ? $paragraph : $current . "\n\n" . $paragraph;
            if (mb_strlen($candidate) > $limit) {
                $parts[] = $current;
                $current = $paragraph;
            } else {
                $current = $candidate;
            }
        }
        if ($current !== '') {
            $parts[] = $current;
        }

        return $parts;
    }
}
