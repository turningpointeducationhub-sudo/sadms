<?php

declare(strict_types=1);

use SalesAgent\Agent\AgentReply;
use SalesAgent\Agent\ConversationContext;
use SalesAgent\Claude\ClaudeApiException;

section('Sales agent: requests and history');

test('the request uses the cached system prompt, tools, adaptive thinking, low effort and fallbacks', function () {
    $h = Harness::make();
    $h->claude->push(FakeClaude::text('Namaste! SADMS helps distributors.'));
    $reply = $h->ask('web_' . str_repeat('a', 32), 'What is SADMS?');
    same('Namaste! SADMS helps distributors.', $reply->text);
    same(AgentReply::OK, $reply->status);
    $req = $h->claude->requests[0];
    same('claude-opus-5-5', $req['model']);
    same(['type' => 'ephemeral'], $req['system'][0]['cache_control']);
    same(['type' => 'ephemeral'], $req['cache_control']);
    same(['type' => 'adaptive'], $req['thinking']);
    same(['effort' => 'low'], $req['output_config']);
    same('default', $req['fallbacks']);
    same(['server-side-fallback-2026-07-01'], $req['betas']);
    same(4, count($req['tools']));
    check(!isset($req['tool_choice']), 'tools allowed on the first round');
    check(strlen($req['metadata']['user_id']) === 32 && !str_contains($req['metadata']['user_id'], 'web_'), 'hashed user id');
});

test('the first turn appends a server note as a system message after the visitor message', function () {
    $h = Harness::make();
    $h->ask('web_' . str_repeat('b', 32), 'Hi');
    $messages = $h->claude->requests[0]['messages'];
    same(2, count($messages));
    same('user', $messages[0]['role']);
    same('Hi', $messages[0]['content'][0]['text']);
    same('system', $messages[1]['role']);
    contains('Today is Saturday, 28 November 2026', $messages[1]['content']);
    contains('chat widget on our website', $messages[1]['content']);
});

test('history is replayed verbatim (thinking signatures intact) and append-only', function () {
    $h = Harness::make();
    $id = 'web_' . str_repeat('c', 32);
    $h->claude->push(FakeClaude::text('First answer', 'sig-first'));
    $h->claude->push(FakeClaude::text('Second answer', 'sig-second'));
    $h->ask($id, 'one');
    $h->ask($id, 'two');
    $first = $h->claude->requests[0]['messages'];
    $second = $h->claude->requests[1]['messages'];
    same(json_encode($first), json_encode(array_slice($second, 0, count($first))), 'earlier messages unchanged');
    same('assistant', $second[2]['role']);
    same(['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-first'], $second[2]['content'][0]);
    same('two', $second[3]['content'][0]['text']);
    same(4, count($second), 'no second date note on the same day');
});

test('a new day adds one dated note; a model without system messages gets it inside the user turn', function () {
    $h = Harness::make();
    $id = 'web_' . str_repeat('d', 32);
    $h->ask($id, 'day one');
    $h->clock->advance('+1 day');
    $h->ask($id, 'day two');
    $last = $h->claude->requests[1]['messages'];
    same('system', end($last)['role']);
    contains('Sunday, 29 November 2026', end($last)['content']);

    $old = Harness::make(['SALES_AGENT_MODEL' => 'claude-sonnet-5']);
    $old->ask('web_' . str_repeat('e', 32), 'hello');
    $req = $old->claude->requests[0];
    same(1, count($req['messages']));
    contains('[Note from our server, not written by the visitor]', $req['messages'][0]['content'][0]['text']);
    same('hello', $req['messages'][0]['content'][1]['text']);
    check(!isset($req['fallbacks']), 'no server-side fallback on that model');
});

test('a changed prompt version drops earlier thinking blocks once', function () {
    $h = Harness::make();
    $id = 'web_' . str_repeat('f', 32);
    $h->ask($id, 'one');
    $h->app->db->run("UPDATE sa_conversations SET prompt_version = 'old' WHERE id = :id", ['id' => $id]);
    $h->ask($id, 'two');
    $messages = $h->claude->requests[1]['messages'];
    same([['type' => 'text', 'text' => '(fake default reply)']], $messages[2]['content']);
    $h->ask($id, 'three');
    $third = $h->claude->requests[2]['messages'];
    same('thinking', $h->storedMessages($id)[4]['content'][0]['type'], 'turns after the change keep their thinking');
    same(json_encode($messages), json_encode(array_slice($third, 0, count($messages))), 'append-only after the one-time strip');
});

test('a "bound to a different conversation" error is recovered by dropping thinking and retrying once', function () {
    $h = Harness::make();
    $id = 'web_' . str_repeat('1', 32);
    $h->ask($id, 'one');
    $h->claude->push(FakeClaude::bindingError());
    $h->claude->push(FakeClaude::text('Recovered'));
    $reply = $h->ask($id, 'two');
    same('Recovered', $reply->text);
    same(3, count($h->claude->requests));
    $retry = $h->claude->requests[2]['messages'];
    foreach ($retry as $m) {
        if ($m['role'] === 'assistant') {
            foreach ($m['content'] as $block) {
                check($block['type'] !== 'thinking', 'thinking removed on retry');
            }
        }
    }
});

section('Sales agent: tools');

test('save_lead stores a cleaned lead, alerts the team once, and returns the result to the model', function () {
    $h = Harness::make();
    $id = 'web_' . str_repeat('2', 32);
    $h->claude->push(FakeClaude::tools([['save_lead', [
        'name' => 'Sunil Jadhav', 'phone' => '98765 43210', 'business_name' => 'Jadhav Distributors',
        'city' => 'Satara', 'salesmen_count' => 8, 'consent_to_contact' => true, 'interest_level' => 'hot',
    ]]]));
    $h->claude->push(FakeClaude::text('Thank you, Sunil ji!'));
    $reply = $h->ask($id, 'My name is Sunil, 9876543210, Jadhav Distributors Satara, 8 salesmen. Please call.');
    same('Thank you, Sunil ji!', $reply->text);
    same(['save_lead'], $reply->toolsUsed);

    $lead = $h->app->leads->findByConversation($id);
    same('+919876543210', $lead['phone']);
    same('Jadhav Distributors', $lead['business_name']);
    same(1, (int) $lead['consent_to_contact']);
    same(1, count($h->mails));
    contains('New lead: Sunil Jadhav, Jadhav Distributors, Satara', $h->mails[0]['subject']);
    contains('https://wa.me/919876543210', $h->mails[0]['body']);
    contains('admin.php?view=' . $id, $h->mails[0]['body']);

    $second = $h->claude->requests[1]['messages'];
    $toolUse = $second[2]['content'][1];
    $toolResult = $second[3]['content'][0];
    same('tool_result', $toolResult['type']);
    same($toolUse['id'], $toolResult['tool_use_id']);
    contains('"ok":true', $toolResult['content']);

    // A later update does not send a second "new lead" e-mail.
    $h->claude->push(FakeClaude::tools([['save_lead', ['pain_points' => 'Delivery disputes']]]));
    $h->claude->push(FakeClaude::text('Noted.'));
    $h->ask($id, 'Main problem is delivery disputes');
    same(1, count($h->mails));
    same('Delivery disputes', $h->app->leads->findByConversation($id)['pain_points']);
});

test('an invalid phone is reported to the model as an error while other fields are saved', function () {
    $h = Harness::make();
    $id = 'web_' . str_repeat('3', 32);
    $h->claude->push(FakeClaude::tools([['save_lead', ['name' => 'Asha', 'phone' => '12345']]]));
    $h->claude->push(FakeClaude::text('Could you check the number?'));
    $h->ask($id, 'Asha, 12345');
    $result = $h->claude->requests[1]['messages'][3]['content'][0];
    same(true, $result['is_error']);
    contains('phone does not look like a valid mobile number', $result['content']);
    same('Asha', $h->app->leads->findByConversation($id)['name']);
    same(0, count($h->mails), 'no alert without a reachable number');
});

test('parallel tool calls return all results in one user message, in order', function () {
    $h = Harness::make();
    $id = 'web_' . str_repeat('4', 32);
    $h->claude->push(FakeClaude::tools([
        ['save_lead', ['salesmen_count' => 12, 'drivers_count' => 3]],
        ['calculate_quote', ['field_users' => 15, 'billing' => 'annual', 'include_launch_offer' => true]],
    ]));
    $h->claude->push(FakeClaude::text('For 15 field users the Growth plan is ₹5,999 a month.'));
    $reply = $h->ask($id, 'Price for 12 salesmen and 3 drivers?');
    same(['save_lead', 'calculate_quote'], $reply->toolsUsed);
    $results = $h->claude->requests[1]['messages'][3]['content'];
    same(2, count($results));
    $quote = json_decode($results[1]['content'], true);
    same('Growth', $quote['plan']);
    same(5999, $quote['monthly_subscription']);
    same('Founding customer offer', $quote['offer']['name']);
});

test('request_demo needs a way to reach the visitor, then records the demo and alerts the team', function () {
    $h = Harness::make();
    $id = 'web_' . str_repeat('5', 32);
    $h->claude->push(FakeClaude::tools([['request_demo', ['preferred_time' => 'Monday 11 am', 'mode' => 'google_meet']]]));
    $h->claude->push(FakeClaude::text('May I have your mobile number?'));
    $h->ask($id, 'Book a demo Monday 11');
    same(true, $h->claude->requests[1]['messages'][3]['content'][0]['is_error'] ?? false);

    $h->claude->push(FakeClaude::tools([
        ['save_lead', ['name' => 'Priya', 'phone' => '9822012345', 'consent_to_contact' => true]],
        ['request_demo', ['preferred_time' => 'Monday 11 am', 'mode' => 'google_meet', 'notes' => 'wants delivery proof']],
    ]));
    $h->claude->push(FakeClaude::text('Done! The team will confirm.'));
    $h->ask($id, 'Priya, 9822012345, yes call me');
    $lead = $h->app->leads->findByConversation($id);
    same(1, (int) $lead['demo_requested']);
    same('Monday 11 am', $lead['demo_preferred_time']);
    same('google_meet', $lead['demo_mode']);
    contains('Demo wish: wants delivery proof', (string) $lead['notes']);
    $subjects = array_column($h->mails, 'subject');
    same(2, count($subjects), implode(' | ', $subjects));
    contains('New lead: Priya', $subjects[0]);
    contains('Demo request: Priya', $subjects[1]);
});

test('handoff_to_human alerts the team with urgency and returns contact details to share', function () {
    $h = Harness::make();
    $id = 'web_' . str_repeat('6', 32);
    $h->claude->push(FakeClaude::tools([['handoff_to_human', ['reason' => 'Wants a contract discussion', 'urgency' => 'high']]]));
    $h->claude->push(FakeClaude::text('Our team will call you.'));
    $h->ask($id, 'I want to talk to a person about the contract');
    $result = json_decode($h->claude->requests[1]['messages'][3]['content'][0]['content'], true);
    same(true, $result['team_alerted']);
    same('+91 98000 00000', $result['contact_details_to_share']['phone']);
    same(false, $result['visitor_reachable']);
    contains('URGENT Call back', $h->mails[0]['subject']);
    same(1, (int) $h->app->leads->findByConversation($id)['handoff_requested']);
});

test('an empty tool input goes back to the API as a JSON object, not an array', function () {
    $h = Harness::make();
    $id = 'web_' . str_repeat('7', 32);
    $h->claude->push(FakeClaude::tools([['save_lead', []]]));
    $h->claude->push(FakeClaude::text('ok'));
    $h->ask($id, 'hello');
    $input = $h->claude->requests[1]['messages'][2]['content'][1]['input'];
    check($input instanceof stdClass, 'input sent as {}');
    same('{}', json_encode($input));
});

test('after the last allowed tool round the model must answer in text', function () {
    $claude = new FakeClaude();
    for ($i = 0; $i < 6; ++$i) {
        $claude->push(FakeClaude::tools([['save_lead', ['notes' => "round {$i}"]]]));
    }
    $h = Harness::make(['SALES_AGENT_MAX_TOOL_ROUNDS' => 2], $claude);
    $reply = $h->ask('web_' . str_repeat('8', 32), 'loop');
    check(!isset($h->claude->requests[0]['tool_choice']));
    same(['type' => 'none'], $h->claude->requests[1]['tool_choice']);
    same(AgentReply::ERROR, $reply->status, 'gives up cleanly when tools keep coming');
    same(3, count($h->claude->requests));
    $stored = $h->storedMessages('web_' . str_repeat('8', 32));
    same('assistant', end($stored)['role'], 'history ends with an assistant turn');
});

section('Sales agent: failures, refusals and limits');

test('a refusal gets a polite fixed reply and keeps the history valid', function () {
    $h = Harness::make();
    $id = 'web_' . str_repeat('9', 32);
    $h->claude->push(['content' => [], 'stop_reason' => 'refusal', 'stop_details' => ['category' => 'cyber'], 'usage' => []]);
    $reply = $h->ask($id, 'something odd');
    same(AgentReply::REFUSAL, $reply->status);
    contains("can't help with that here", $reply->text);
    $stored = $h->storedMessages($id);
    same(['user', 'system', 'assistant'], array_column($stored, 'role'));
});

test('an API error on the first call returns a fixed reply and stores nothing', function () {
    $h = Harness::make();
    $id = 'web_' . str_repeat('0', 32);
    $h->claude->push(new ClaudeApiException('Overloaded', 529));
    $reply = $h->ask($id, 'hello');
    same(AgentReply::ERROR, $reply->status);
    contains('call +91 98000 00000', $reply->text);
    same([], $h->storedMessages($id));
    same(0, $h->app->conversations->find($id)['user_turns']);
});

test('an API error after a tool ran closes the turn so the stored history stays valid', function () {
    $h = Harness::make();
    $id = 'web_' . str_repeat('ab', 16);
    $h->claude->push(FakeClaude::tools([['save_lead', ['name' => 'Kiran', 'phone' => '9988776655', 'consent_to_contact' => true]]]));
    $h->claude->push(new ClaudeApiException('Overloaded', 529));
    $reply = $h->ask($id, 'Kiran 9988776655');
    same(AgentReply::ERROR, $reply->status);
    same(['user', 'system', 'assistant', 'user', 'assistant'], array_column($h->storedMessages($id), 'role'));
    same('Kiran', $h->app->leads->findByConversation($id)['name'], 'the tool effect is kept');
});

test('the daily API-call cap stops calls without storing a half turn', function () {
    $h = Harness::make(['DAILY_API_CALL_CAP' => 1]);
    $id = 'web_' . str_repeat('cd', 16);
    same(AgentReply::OK, $h->ask($id, 'one')->status);
    $reply = $h->ask($id, 'two');
    same(AgentReply::BUDGET, $reply->status);
    same(1, count($h->claude->requests));
    same(1, $h->app->conversations->find($id)['user_turns']);
    same(1, (int) $h->app->usage->day('2026-11-28')['api_calls']);
});

test('long conversations are capped without calling the API', function () {
    $h = Harness::make(['MAX_TURNS_PER_CONVERSATION' => 5]);
    $id = 'web_' . str_repeat('ef', 16);
    for ($i = 0; $i < 5; ++$i) {
        $h->ask($id, "message {$i}");
    }
    $reply = $h->ask($id, 'one more');
    same(AgentReply::CAPPED, $reply->status);
    same(5, count($h->claude->requests));
});

test('a conversation already being answered returns "busy" without a second API call', function () {
    $h = Harness::make();
    $id = 'web_' . str_repeat('12', 16);
    $h->ask($id, 'first');
    $h->app->conversations->acquire($id, $h->clock->now()->getTimestamp());
    $reply = $h->ask($id, 'second');
    same(AgentReply::BUSY, $reply->status);
    same(1, count($h->claude->requests));
    $h->clock->advance('+3 minutes');
    same(AgentReply::OK, $h->ask($id, 'third')->status, 'a stale lock expires');
});

test('token usage is tallied per conversation and per day', function () {
    $h = Harness::make();
    $id = 'web_' . str_repeat('34', 16);
    $h->ask($id, 'hello');
    $row = $h->app->conversations->find($id);
    same(100, (int) $row['input_tokens']);
    same(9000, (int) $row['cache_read_tokens']);
    same(20, (int) $h->app->usage->day('2026-11-28')['output_tokens']);
});

test('the console channel works through the same agent', function () {
    $h = Harness::make();
    $reply = $h->app->agent->reply(new ConversationContext('cli_' . str_repeat('5', 32), 'cli'), 'test');
    same(AgentReply::OK, $reply->status);
    contains('internal test console', $h->claude->requests[0]['messages'][1]['content']);
});
