<?php

declare(strict_types=1);

namespace SalesAgent;

final class SystemClock implements Clock
{
    private \DateTimeZone $zone;

    public function __construct(string $timezone = 'Asia/Kolkata')
    {
        try {
            $this->zone = new \DateTimeZone($timezone);
        } catch (\Exception) {
            $this->zone = new \DateTimeZone('Asia/Kolkata');
        }
    }

    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', $this->zone);
    }
}
