<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\TallyAgentTokens;
use App\Domain\TallySyncQueue;
use App\Domain\TallySyncSettings;
use App\Support\Clock;

/**
 * The two routes the Tally agent (tools/tally-agent, on the office PC) calls. Authenticated here by the agent token
 * (TallyAgentTokens), not by a user session — so routes.php declares no roles for them. Every response is scoped to
 * the token's own tenant. The agent never sends business data: only its heartbeat and TallyPrime's raw answers.
 */
final class TallyAgentController
{
    /** Oldest agent this API speaks to; the agent logs a warning below it. */
    public const MIN_AGENT_VERSION = '1.0.0';
    private const POLL_SECONDS = 60;

    /** Heartbeat + "give me work": the next ready jobs, each with the exact XML to post to TallyPrime. */
    public function poll(Request $request): never
    {
        $agent = TallyAgentTokens::authenticate($request->bearerToken());
        $body = $request->all();
        $info = is_array($body['agent'] ?? null) ? $body['agent'] : [];
        $tally = is_array($body['tally'] ?? null) ? $body['tally'] : [];
        TallyAgentTokens::heartbeat($agent, $info, $tally, $request->ip());

        $settings = TallySyncSettings::forTenant((string) $agent['tenant_id']);
        $capacity = max(1, min(TallySyncQueue::MAX_BATCH, (int) ($body['capacity'] ?? 10)));
        // "node agent.mjs --check": heartbeat and settings only — nothing is planned or handed out.
        $result = ($body['checkOnly'] ?? false) === true
            ? ['enabled' => TallySyncSettings::blockedReason($settings) === null, 'message' => TallySyncSettings::blockedReason($settings), 'jobs' => [], 'more' => false]
            : TallySyncQueue::poll($agent, $settings, $tally, $capacity);

        Response::json($result + [
            'companyName' => $settings['companyName'],
            'pollSeconds' => self::POLL_SECONDS,
            'serverTime' => Clock::utc(),
            'minAgentVersion' => self::MIN_AGENT_VERSION,
        ]);
    }

    /** TallyPrime's answer for each job handed out. SADMS decides what the answer means. */
    public function results(Request $request): never
    {
        $agent = TallyAgentTokens::authenticate($request->bearerToken());
        $results = $request->input('results');
        if (!is_array($results) || $results === [] || count($results) > 100 || !array_is_list($results)) {
            throw HttpException::validation(['results' => ['Send 1 to 100 results.']]);
        }

        Response::json(['outcomes' => TallySyncQueue::recordResults($agent, $results)]);
    }
}
