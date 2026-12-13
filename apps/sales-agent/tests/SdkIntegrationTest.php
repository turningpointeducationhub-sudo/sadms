<?php

declare(strict_types=1);

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use SalesAgent\Agent\AgentReply;
use SalesAgent\Claude\AnthropicSdkClient;

section('Real SDK client over a mocked HTTP transport');

/**
 * Runs the agent with the official SDK client; only the network is faked, so this checks the exact
 * JSON the Claude API would receive, including replayed history decoded from earlier responses.
 *
 * @param list<array<string, mixed>|Response> $responses
 * @return array{0: Harness, 1: ArrayObject<int, array<string, mixed>>}
 */
function sdkHarness(array $responses, array $env = []): array
{
    $history = new ArrayObject();
    $queue = array_map(static fn ($r) => $r instanceof Response ? $r : new Response(200, ['Content-Type' => 'application/json'], json_encode($r)), $responses);
    $stack = HandlerStack::create(new MockHandler($queue));
    $stack->push(Middleware::history($history));
    $client = new Anthropic\Client(apiKey: 'sk-ant-test', requestOptions: ['transporter' => new Guzzle(['handler' => $stack])]);
    $claude = new AnthropicSdkClient($client, 30.0, 0);
    $h = new Harness(new FakeClaude(), FixedClock::at('2026-11-28 11:00:00'), new FakeHttp(), new CaptureSender(), $env);
    $mailer = static fn (): bool => true;
    $h->app = new SalesAgent\App($h->app->config, $claude, $h->clock, $h->http, $mailer, $h->sender, logger: new SalesAgent\Logger(null));

    return [$h, $history];
}

/** @param ArrayObject<int, array<string, mixed>> $history */
function sentBody(ArrayObject $history, int $i): array
{
    return json_decode((string) $history[$i]['request']->getBody(), true);
}

test('a full tool loop produces valid Messages API requests through the SDK', function () {
    $toolTurn = FakeClaude::tools([['calculate_quote', ['field_users' => 8, 'billing' => 'annual']], ['handoff_to_human', ['reason' => 'Wants a call', 'urgency' => 'normal']]], 'sig-1');
    $toolTurn['content'][] = ['type' => 'tool_use', 'id' => 'toolu_empty', 'name' => 'save_lead', 'input' => new stdClass()];
    [$h, $history] = sdkHarness([$toolTurn, FakeClaude::text('Starter with 3 extra users is ₹4,046 a month.', 'sig-2'), FakeClaude::text('Second turn', 'sig-3')]);

    $id = 'web_' . str_repeat('5d', 16);
    $reply = $h->ask($id, '8 salesmen, price?');
    same(AgentReply::OK, $reply->status);
    same('Starter with 3 extra users is ₹4,046 a month.', $reply->text);
    same(['calculate_quote', 'handoff_to_human', 'save_lead'], $reply->toolsUsed);

    $first = $history[0]['request'];
    same('https://api.anthropic.com/v1/messages', (string) $first->getUri());
    same('server-side-fallback-2026-07-01', $first->getHeaderLine('anthropic-beta'));
    same('Bearer sk-ant-test', $first->getHeaderLine('Authorization'), 'the SDK sends the API key');
    $body1 = sentBody($history, 0);
    same('claude-opus-5-5', $body1['model']);
    same('default', $body1['fallbacks']);
    same(['effort' => 'low'], $body1['output_config']);
    same('ephemeral', $body1['system'][0]['cache_control']['type']);
    same('system', $body1['messages'][1]['role']);
    same(true, $body1['tools'][0]['strict']);
    check(isset($body1['tools'][0]['input_schema']['properties']['phone']), 'input_schema sent in snake_case');

    $raw2 = (string) $history[1]['request']->getBody();
    $body2 = json_decode($raw2, true);
    same('assistant', $body2['messages'][2]['role']);
    $thinking = $body2['messages'][2]['content'][0];
    ksort($thinking);
    same(['signature' => 'sig-1', 'thinking' => '', 'type' => 'thinking'], $thinking, 'thinking block replayed unchanged');
    contains('"input":{}', $raw2, 'empty tool input replayed as an object');
    $results = $body2['messages'][3]['content'];
    same(3, count($results));
    same('tool_result', $results[0]['type']);
    same($body2['messages'][2]['content'][1]['id'], $results[0]['tool_use_id']);
    same('Starter', json_decode($results[0]['content'], true)['plan']);

    // Second visitor turn replays everything stored so far, byte-for-byte the same JSON values.
    $h->ask($id, 'ok');
    $body3 = sentBody($history, 2);
    same(json_encode($body2['messages']), json_encode(array_slice($body3['messages'], 0, count($body2['messages']))));
    same('sig-2', $body3['messages'][4]['content'][0]['signature']);
});

test('API errors from the SDK become fixed replies; a binding error is retried without thinking', function () {
    $overloaded = new Response(529, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']]));
    [$h, $history] = sdkHarness([$overloaded]);
    $reply = $h->ask('web_' . str_repeat('6e', 16), 'hi');
    same(AgentReply::ERROR, $reply->status);

    $binding = new Response(400, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'messages.2.content.0: Invalid `signature` in `thinking` block. The block is bound to a different conversation.']]));
    [$h2, $history2] = sdkHarness([FakeClaude::text('first', 'sig-a'), $binding, FakeClaude::text('recovered', 'sig-b')]);
    $id = 'web_' . str_repeat('7f', 16);
    $h2->ask($id, 'one');
    same('recovered', $h2->ask($id, 'two')->text);
    $retry = sentBody($history2, 2);
    not_contains('sig-a', json_encode($retry), 'old thinking dropped on retry');
});
