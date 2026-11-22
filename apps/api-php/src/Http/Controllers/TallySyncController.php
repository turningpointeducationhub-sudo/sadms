<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\TallyAgentTokens;
use App\Domain\TallySyncQueue;
use App\Domain\TallySyncSettings;
use App\Support\Uuid;

/**
 * Tally Sync screen (admin). SUPER_ADMIN only — on the route AND re-checked here, because this configures what is
 * posted into the company's books and hands out the agent credential. Tenant always from the session.
 */
final class TallySyncController
{
    public function status(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $tenantId = Auth::tenantId();
        Response::json(['settings' => TallySyncSettings::forTenant($tenantId)] + TallySyncQueue::summary($tenantId));
    }

    public function updateSettings(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        Response::json(TallySyncSettings::save(Auth::tenantId(), $request->all()));
    }

    /** "Sync now": find new invoices, receipts, ... and queue them. The agent sends them on its next poll. */
    public function plan(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $tenantId = Auth::tenantId();
        Response::json(TallySyncQueue::planNow($tenantId, TallySyncSettings::forTenant($tenantId)));
    }

    public function jobs(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $q = $request->queryAll();
        $result = TallySyncQueue::list(Auth::tenantId(), self::opt($q['status'] ?? null), self::opt($q['type'] ?? null),
            self::opt($q['q'] ?? null), (int) ($q['page'] ?? 1));
        Response::paginated($result['items'], $result['total'], $result['page'], $result['perPage']);
    }

    public function job(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $tenantId = Auth::tenantId();
        Response::json(TallySyncQueue::detail($tenantId, self::id($params), TallySyncSettings::forTenant($tenantId)));
    }

    public function retry(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');
        Response::json(TallySyncQueue::retry(Auth::tenantId(), self::id($params), Auth::id()));
    }

    public function retryFailed(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        Response::json(['queued' => TallySyncQueue::retryAllFailed(Auth::tenantId(), Auth::id())]);
    }

    public function skip(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $reason = $request->input('reason');
        Response::json(TallySyncQueue::skip(Auth::tenantId(), self::id($params), is_string($reason) ? $reason : '', Auth::id()));
    }

    public function rename(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $tenantId = Auth::tenantId();
        $name = $request->input('name');
        Response::json(TallySyncQueue::rename($tenantId, self::id($params), is_string($name) ? $name : '', Auth::id(),
            TallySyncSettings::forTenant($tenantId)));
    }

    /** Waiting masters or vouchers as one Tally import file, for a hand test in a scratch company. Read-only. */
    public function testFile(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $tenantId = Auth::tenantId();
        $kind = (string) $request->query('kind', 'masters');
        $file = TallySyncQueue::testFile($tenantId, TallySyncSettings::forTenant($tenantId), $kind);

        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Disposition: attachment; filename="SADMS_Tally_test_' . $kind . '.xml"');
        header('X-Item-Count: ' . $file['count']);
        header('X-Skipped-Count: ' . count($file['skipped']));
        header('Cache-Control: no-store');
        echo $file['xml'];
        exit;
    }

    public function createToken(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $name = $request->input('name');
        Response::created(TallyAgentTokens::create(Auth::tenantId(), is_string($name) ? $name : '', Auth::id()));
    }

    public function revokeToken(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');
        Response::json(TallyAgentTokens::revoke(Auth::tenantId(), (string) ($params['id'] ?? ''), Auth::id()));
    }

    private static function id(array $params): string
    {
        $id = (string) ($params['id'] ?? '');
        if (!Uuid::isValid($id)) {
            throw HttpException::notFound('Sync item');
        }

        return $id;
    }

    private static function opt(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
