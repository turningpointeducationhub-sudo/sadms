<?php declare(strict_types=1);

namespace App\Assistant;

/**
 * P22 — typed-text matching for the SADMS Help Assistant. Plain, reviewable rules (knowledge/intents.json) plus the
 * help-topic keywords in sadms_guide.json. No AI, no external service. Returns ranked candidates; the engine decides
 * whether to answer or ask the user to choose.
 */
final class Intents
{
    private static ?array $doc = null;

    public static function doc(): array
    {
        if (self::$doc === null) {
            self::$doc = json_decode((string) file_get_contents(__DIR__ . '/knowledge/intents.json'), true, 64, JSON_THROW_ON_ERROR);
        }

        return self::$doc;
    }

    /** @return array<string,mixed>|null */
    public static function get(string $id): ?array
    {
        foreach (self::doc()['intents'] as $i) {
            if ($i['id'] === $id) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @return list<array{intent:string,score:int,priority:int,needs:?string}> best first
     */
    public static function match(string $text, string $role): array
    {
        // Phone keyboards type curly quotes ("can’t"); rules are written with straight ones.
        $text = str_replace(['’', '‘', '`'], "'", $text);
        $t = ' ' . mb_strtolower(preg_replace('/\s+/u', ' ', $text) ?? $text) . ' ';
        $found = [];
        $covered = [];
        foreach (self::doc()['intents'] as $i) {
            if (!in_array($role, $i['roles'], true)) {
                continue;
            }
            $score = 0;
            foreach ($i['phrases'] ?? [] as $p) {
                if (self::contains($t, mb_strtolower($p))) {
                    $score += mb_strlen($p) >= 6 ? 3 : 2;
                }
            }
            foreach ($i['regex'] ?? [] as $re) {
                if (preg_match('/' . $re . '/iu', $t) === 1) {
                    $score += 4;
                }
            }
            if ($score > 0) {
                $found[$i['id']] = ['intent' => $i['id'], 'score' => $score, 'priority' => (int) ($i['priority'] ?? 1), 'needs' => $i['needs'] ?? null];
                foreach ($i['covers'] ?? [] as $c) {
                    $covered[$c] = true;
                }
            }
        }
        // Help topics from the guide's keywords (role-filtered), unless a live intent already covers them.
        foreach (Knowledge::search($text, $role, 3) as $h) {
            $id = 'help:' . $h['id'];
            if (isset($covered[$h['id']]) || isset($found[$id])) {
                continue;
            }
            $found[$id] = ['intent' => $id, 'score' => (int) $h['score'], 'priority' => 1, 'needs' => null];
        }
        $list = array_values($found);
        usort($list, static fn (array $a, array $b): int => [$b['score'], $b['priority']] <=> [$a['score'], $a['priority']]);

        return $list;
    }

    /** Latin phrases match at a word start ("owe" ⊂ "owes"); Devanagari phrases match anywhere (inflected forms). */
    private static function contains(string $haystack, string $phrase): bool
    {
        if ($phrase === '') {
            return false;
        }
        if (preg_match('/\p{Devanagari}/u', $phrase) === 1) {
            return mb_strpos($haystack, $phrase) !== false;
        }

        return preg_match('/(?<![\p{L}\p{N}])' . preg_quote($phrase, '/') . '/u', $haystack) === 1;
    }
}
