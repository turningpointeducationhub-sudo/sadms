<?php

declare(strict_types=1);

namespace SalesAgent\Notify;

interface HttpPoster
{
    /**
     * POST a JSON body.
     *
     * @param array<string, mixed> $json
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    public function postJson(string $url, array $json, array $headers = []): array;
}
