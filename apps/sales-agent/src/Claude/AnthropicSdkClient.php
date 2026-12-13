<?php

declare(strict_types=1);

namespace SalesAgent\Claude;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Core\Exceptions\APIException;

/**
 * The real client: the official Anthropic PHP SDK (anthropic-ai/sdk), beta Messages endpoint so the
 * server-side refusal fallback can be enabled.
 */
final class AnthropicSdkClient implements ClaudeClient
{
    private const KEY_MAP = [
        'max_tokens' => 'maxTokens',
        'messages' => 'messages',
        'model' => 'model',
        'system' => 'system',
        'tools' => 'tools',
        'tool_choice' => 'toolChoice',
        'cache_control' => 'cacheControl',
        'output_config' => 'outputConfig',
        'thinking' => 'thinking',
        'fallbacks' => 'fallbacks',
        'metadata' => 'metadata',
        'betas' => 'betas',
    ];

    public function __construct(private readonly Client $client, private readonly float $timeout, private readonly int $maxRetries)
    {
    }

    public static function create(string $apiKey, float $timeout, int $maxRetries): self
    {
        return new self(new Client(apiKey: $apiKey), $timeout, $maxRetries);
    }

    public function createMessage(array $request): array
    {
        $args = [];
        foreach (self::KEY_MAP as $wire => $param) {
            if (array_key_exists($wire, $request) && $request[$wire] !== null) {
                $args[$param] = $request[$wire];
            }
        }
        $args['requestOptions'] = ['timeout' => $this->timeout, 'maxRetries' => $this->maxRetries];

        try {
            $message = $this->client->beta->messages->create(...$args);
        } catch (APIException $e) {
            throw new ClaudeApiException(self::describe($e), $e->status, $e);
        } catch (AnthropicException $e) {
            throw new ClaudeApiException($e->getMessage(), null, $e);
        }

        // jsonSerialize() yields the API wire format; decode it to plain arrays for storage.
        $wire = json_decode(json_encode($message, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($wire)) {
            throw new ClaudeApiException('Unexpected response shape from the Messages API');
        }

        return $wire;
    }

    private static function describe(APIException $e): string
    {
        $body = $e->body;
        if (is_array($body) && isset($body['error']['message']) && is_string($body['error']['message'])) {
            return $body['error']['message'];
        }

        return $e->getMessage();
    }
}
