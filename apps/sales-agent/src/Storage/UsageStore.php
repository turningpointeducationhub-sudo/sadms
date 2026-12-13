<?php

declare(strict_types=1);

namespace SalesAgent\Storage;

/**
 * Daily API-call budget and token tallies, so a traffic spike or abuse can never run up a large bill.
 */
final class UsageStore
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Reserves one API call for the day. False once the day's cap is used up. */
    public function tryReserveCall(string $day, int $cap): bool
    {
        $this->db->insertIgnore('sa_daily_usage', ['day' => $day, 'api_calls' => 0]);

        return $this->db->run(
            'UPDATE sa_daily_usage SET api_calls = api_calls + 1 WHERE day = :d AND api_calls < :cap',
            ['d' => $day, 'cap' => $cap],
        )->rowCount() === 1;
    }

    /** @param array{input?: int, output?: int, cache_read?: int, cache_write?: int} $usage */
    public function addTokens(string $day, array $usage): void
    {
        $this->db->run(
            'UPDATE sa_daily_usage SET input_tokens = input_tokens + :i, output_tokens = output_tokens + :o,
                cache_read_tokens = cache_read_tokens + :cr, cache_write_tokens = cache_write_tokens + :cw WHERE day = :d',
            [
                'i' => $usage['input'] ?? 0,
                'o' => $usage['output'] ?? 0,
                'cr' => $usage['cache_read'] ?? 0,
                'cw' => $usage['cache_write'] ?? 0,
                'd' => $day,
            ],
        );
    }

    /** @return array<string, mixed>|null */
    public function day(string $day): ?array
    {
        return $this->db->one('SELECT * FROM sa_daily_usage WHERE day = :d', ['d' => $day]);
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $days = 14): array
    {
        $days = max(1, min(366, $days));

        return $this->db->all("SELECT * FROM sa_daily_usage ORDER BY day DESC LIMIT {$days}");
    }
}
