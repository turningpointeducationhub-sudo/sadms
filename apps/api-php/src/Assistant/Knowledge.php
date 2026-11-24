<?php declare(strict_types=1);

namespace App\Assistant;

/**
 * P22 — the versioned, verified "how SADMS works" guide (knowledge/sadms_guide.json). A small keyword index is enough
 * for ~20 articles: no vector database, no external store, loaded once per request and filtered by the caller's role
 * so an article for another role (e.g. CA / Tally Export for a driver) is never offered.
 */
final class Knowledge
{
    private static ?array $doc = null;

    /** @return array{version:string,verifiedAgainst:string,articles:list<array<string,mixed>>} */
    public static function doc(): array
    {
        if (self::$doc === null) {
            $raw = file_get_contents(__DIR__ . '/knowledge/sadms_guide.json');
            $doc = json_decode((string) $raw, true, 64, JSON_THROW_ON_ERROR);
            self::$doc = $doc;
        }

        return self::$doc;
    }

    public static function version(): string
    {
        return (string) self::doc()['version'];
    }

    /** @return array<string,mixed>|null */
    public static function article(string $id, string $role): ?array
    {
        foreach (self::doc()['articles'] as $a) {
            if ($a['id'] === $id && in_array($role, $a['roles'], true)) {
                return $a;
            }
        }

        return null;
    }

    /**
     * Best matching articles for this role. Score = keyword hits (multilingual keyword lists) + id/label words.
     *
     * @return list<array{id:string,score:int,article:array<string,mixed>}>
     */
    public static function search(string $query, string $role, int $limit = 3): array
    {
        $q = mb_strtolower($query);
        $hits = [];
        foreach (self::doc()['articles'] as $a) {
            if (!in_array($role, $a['roles'], true)) {
                continue;
            }
            $score = 0;
            foreach ($a['keywords'] as $kw) {
                $kw = mb_strtolower($kw);
                if ($kw !== '' && mb_strpos($q, $kw) !== false) {
                    $score += mb_strlen($kw) >= 6 ? 3 : 2;
                }
            }
            foreach (preg_split('/[_\s]+/', $a['id']) as $w) {
                if (mb_strlen($w) >= 4 && mb_strpos($q, $w) !== false) {
                    $score += 1;
                }
            }
            if ($score > 0) {
                $hits[] = ['id' => $a['id'], 'score' => $score, 'article' => $a];
            }
        }
        usort($hits, static fn (array $x, array $y): int => $y['score'] <=> $x['score']);

        return array_slice($hits, 0, $limit);
    }
}
