<?php

declare(strict_types=1);

namespace SalesAgent\Notify;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

final class GuzzlePoster implements HttpPoster
{
    private Client $client;

    public function __construct(float $timeoutSeconds = 8.0)
    {
        $this->client = new Client(['timeout' => $timeoutSeconds, 'connect_timeout' => 5, 'http_errors' => false]);
    }

    public function postJson(string $url, array $json, array $headers = []): array
    {
        try {
            $response = $this->client->post($url, ['json' => $json, 'headers' => $headers]);

            return ['status' => $response->getStatusCode(), 'body' => (string) $response->getBody()];
        } catch (GuzzleException $e) {
            return ['status' => 0, 'body' => $e->getMessage()];
        }
    }
}
