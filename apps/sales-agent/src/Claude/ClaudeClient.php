<?php

declare(strict_types=1);

namespace SalesAgent\Claude;

/**
 * One call to the Messages API. Requests and responses are plain arrays in the API's wire format
 * (snake_case), which is also how conversations are stored.
 */
interface ClaudeClient
{
    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     * @throws ClaudeApiException
     */
    public function createMessage(array $request): array;
}
