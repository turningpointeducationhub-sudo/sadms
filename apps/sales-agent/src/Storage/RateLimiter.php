<?php

declare(strict_types=1);

namespace SalesAgent\Storage;

/**
 * Sliding-window counters in the database (works on shared hosting with several PHP workers).
 */
final class RateLimiter
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Records a hit and returns true, or returns false when the bucket is already full. */
    public function hit(string $bucket, int $limit, int $windowSeconds, int $now): bool
    {
        if (random_int(1, 50) === 1) {
            $this->db->run('DELETE FROM sa_rate_events WHERE created_at < :t', ['t' => $now - 2 * 86400]);
        }
        $row = $this->db->one(
            'SELECT COUNT(*) AS n FROM sa_rate_events WHERE bucket = :b AND created_at > :since',
            ['b' => $bucket, 'since' => $now - $windowSeconds],
        );
        if ((int) ($row['n'] ?? 0) >= $limit) {
            return false;
        }
        $this->db->insert('sa_rate_events', ['bucket' => substr($bucket, 0, 120), 'created_at' => $now]);

        return true;
    }

    public function count(string $bucket, int $windowSeconds, int $now): int
    {
        $row = $this->db->one(
            'SELECT COUNT(*) AS n FROM sa_rate_events WHERE bucket = :b AND created_at > :since',
            ['b' => $bucket, 'since' => $now - $windowSeconds],
        );

        return (int) ($row['n'] ?? 0);
    }
}
