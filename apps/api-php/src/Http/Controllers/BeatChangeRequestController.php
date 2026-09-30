<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ListQuery;
use App\Core\Presenter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Domain\BeatSchedule;
use App\Support\Clock;
use App\Support\Uuid;

/**
 * A Sales Executive working more than one of their own beats in a day, one at
 * a time, in sequence — not the beat's permanent owner changing, and never a
 * combined multi-beat retailer list. Only a SUPER_ADMIN decision moves the
 * day's one active beat; the executive only ever proposes.
 *
 * Deliberately small: two states past PENDING (APPROVED, REJECTED), no
 * generic workflow engine, no reuse beyond what attendance_records and
 * sales_executive_routes already establish.
 */
final class BeatChangeRequestController
{
    private const SORTABLE = ['requested_at', 'decided_at', 'status'];

    /**
     * A Sales Executive proposes switching today's active beat to one they
     * already own. Every rule here is server-side and re-checked at approval
     * time too — a request row records intent, it does not itself move
     * anything.
     */
    public function create(Request $request): never
    {
        $executiveId = Auth::salesExecutiveId();

        if ($executiveId === null) {
            throw HttpException::forbidden('Your account is not linked to a sales executive profile.');
        }

        $tenantId = Auth::tenantId();

        // Trimmed before Validator ever sees it: the generic 'required' check
        // only rejects an empty string, so a whitespace-only reason would
        // otherwise sail through as "present".
        $raw = $request->all();
        if (isset($raw['reason']) && is_string($raw['reason'])) {
            $raw['reason'] = trim($raw['reason']);
        }

        $data = Validator::validate($raw, [
            'requestedRouteId' => 'required|uuid',
            'reason' => 'required|string|max:500',
        ]);
        $requestedRouteId = (string) $data['requestedRouteId'];
        $reason = (string) $data['reason'];

        $route = Database::selectOne(
            'SELECT id FROM routes WHERE id = :id AND tenant_id = :t AND deleted_at IS NULL',
            ['id' => $requestedRouteId, 't' => $tenantId]
        );

        if ($route === null) {
            throw HttpException::businessRule('requestedRouteId', 'That beat does not exist.');
        }

        if (!BeatSchedule::ownsRoute($executiveId, $tenantId, $requestedRouteId)) {
            throw HttpException::businessRule('requestedRouteId',
                'You may only request a beat that is already assigned to you.');
        }

        $attendance = Database::selectOne(
            'SELECT id, active_route_id, status FROM attendance_records
              WHERE tenant_id = :tenant AND sales_executive_id = :exec
                AND attendance_date = :date AND deleted_at IS NULL',
            ['tenant' => $tenantId, 'exec' => $executiveId, 'date' => Clock::businessDate('Y-m-d')]
        );

        if ($attendance === null || $attendance['status'] !== 'PUNCHED_IN') {
            throw HttpException::businessRule('requestedRouteId',
                'Punch in first — a beat change needs today\'s attendance to be open.');
        }

        if ($attendance['active_route_id'] === $requestedRouteId) {
            throw HttpException::businessRule('requestedRouteId', 'That is already your active beat.');
        }

        $created = Database::transaction(function () use ($executiveId, $tenantId, $attendance, $requestedRouteId, $reason): array {
            // Mirrors punchIn()'s own double-submit guard: the SELECT above is
            // the friendly check, this locked re-check under the transaction
            // is what actually prevents two requests racing into two PENDING
            // rows for the same day.
            $racedPending = Database::selectOne(
                'SELECT id FROM beat_change_requests
                  WHERE attendance_record_id = :att AND status = "PENDING"
                  FOR UPDATE',
                ['att' => $attendance['id']]
            );

            if ($racedPending !== null) {
                throw HttpException::conflict('You already have a beat change request awaiting a decision.');
            }

            $id = Uuid::v4();

            Database::insert('beat_change_requests', [
                'id' => $id,
                'tenant_id' => $tenantId,
                'sales_executive_id' => $executiveId,
                'attendance_record_id' => $attendance['id'],
                'from_route_id' => $attendance['active_route_id'],
                'requested_route_id' => $requestedRouteId,
                'reason' => $reason,
                'status' => 'PENDING',
                'requested_at' => Clock::utc(),
                'created_at' => Clock::utc(),
                'updated_at' => Clock::utc(),
            ]);

            return $this->find($id, $tenantId);
        });

        Audit::record('requested', 'beat_change_request', $created['id'],
            sprintf('Requested beat change to %s', $requestedRouteId));

        Response::created(['request' => $this->present($created)]);
    }

    /**
     * SUPER_ADMIN listing — ?status=PENDING for the approval queue, omitted
     * for the full history.
     */
    public function index(Request $request): never
    {
        $query = new ListQuery($request, self::SORTABLE, 'requested_at', 'desc');
        $status = $request->query('status');

        $where = ['bcr.tenant_id = :tenant'];
        $params = ['tenant' => Auth::tenantId()];

        if (is_string($status) && $status !== '') {
            $where[] = 'bcr.status = :status';
            $params['status'] = $status;
        }

        $whereSql = implode(' AND ', $where);
        $total = (int) Database::scalar("SELECT COUNT(*) FROM beat_change_requests bcr WHERE $whereSql", $params);

        $rows = Database::select(
            sprintf(
                'SELECT bcr.*, u.name AS executive_name, se.employee_code,
                        fr.name AS from_route_name, rr.name AS requested_route_name,
                        du.name AS decided_by_name
                   FROM beat_change_requests bcr
                   JOIN sales_executives se ON se.id = bcr.sales_executive_id
                   JOIN users u ON u.id = se.user_id
                   LEFT JOIN routes fr ON fr.id = bcr.from_route_id
                   JOIN routes rr ON rr.id = bcr.requested_route_id
                   LEFT JOIN users du ON du.id = bcr.decided_by_id
                  WHERE %s %s LIMIT %d OFFSET %d',
                $whereSql, $query->orderBy('bcr'), $query->perPage, $query->offset()
            ),
            $params
        );

        Response::paginated(array_map([$this, 'present'], $rows), $total, $query->page, $query->perPage);
    }

    /**
     * Approve: the request's requested beat becomes today's active beat.
     *
     * Everything the request row asserted at creation is re-verified here,
     * under a row lock, because the world may have moved between the
     * request and the decision — the beat could have been unassigned from
     * this executive in the meantime, for instance.
     */
    public function approve(Request $request, array $params): never
    {
        $this->decide($params['id'], true, $request);
    }

    public function reject(Request $request, array $params): never
    {
        $this->decide($params['id'], false, $request);
    }

    private function decide(string $id, bool $approve, Request $request): never
    {
        $tenantId = Auth::tenantId();
        $remarks = Validator::validate($request->all(), ['remarks' => 'nullable|string|max:500'])['remarks'] ?? null;

        $updated = Database::transaction(function () use ($id, $tenantId, $approve, $remarks): array {
            $existing = Database::selectOne(
                'SELECT * FROM beat_change_requests WHERE id = :id AND tenant_id = :t FOR UPDATE',
                ['id' => $id, 't' => $tenantId]
            );

            if ($existing === null) {
                throw HttpException::notFound('Beat change request');
            }

            if ($existing['status'] !== 'PENDING') {
                throw HttpException::conflict('This request has already been decided.');
            }

            if ($approve) {
                // Ownership can have changed since the request was raised —
                // re-checked fresh rather than trusting the row's own intent.
                if (!BeatSchedule::ownsRoute(
                    (string) $existing['sales_executive_id'], $tenantId, (string) $existing['requested_route_id']
                )) {
                    throw HttpException::businessRule('requestedRouteId',
                        'That beat is no longer assigned to this executive.');
                }

                $attendance = Database::selectOne(
                    'SELECT id FROM attendance_records
                      WHERE id = :id AND tenant_id = :t AND sales_executive_id = :e AND deleted_at IS NULL',
                    ['id' => $existing['attendance_record_id'], 't' => $tenantId, 'e' => $existing['sales_executive_id']]
                );

                if ($attendance === null) {
                    throw HttpException::businessRule('requestedRouteId',
                        'The attendance day this request belongs to could not be verified.');
                }

                Database::update(
                    'attendance_records',
                    ['active_route_id' => $existing['requested_route_id'], 'updated_at' => Clock::utc()],
                    'id = :id AND tenant_id = :t',
                    ['id' => (string) $existing['attendance_record_id'], 't' => $tenantId]
                );
            }

            Database::update(
                'beat_change_requests',
                [
                    'status' => $approve ? 'APPROVED' : 'REJECTED',
                    'decided_by_id' => Auth::id(),
                    'decided_at' => Clock::utc(),
                    'remarks' => $remarks,
                    'updated_at' => Clock::utc(),
                ],
                'id = :id AND tenant_id = :t',
                ['id' => $id, 't' => $tenantId]
            );

            return $this->find($id, $tenantId);
        });

        Audit::record($approve ? 'approved' : 'rejected', 'beat_change_request', $id,
            sprintf('Beat change request %s', $approve ? 'approved' : 'rejected'));

        Response::json(['request' => $this->present($updated)]);
    }

    private function find(string $id, string $tenantId): array
    {
        $row = Database::selectOne(
            'SELECT bcr.*, u.name AS executive_name, se.employee_code,
                    fr.name AS from_route_name, rr.name AS requested_route_name,
                    du.name AS decided_by_name
               FROM beat_change_requests bcr
               JOIN sales_executives se ON se.id = bcr.sales_executive_id
               JOIN users u ON u.id = se.user_id
               LEFT JOIN routes fr ON fr.id = bcr.from_route_id
               JOIN routes rr ON rr.id = bcr.requested_route_id
               LEFT JOIN users du ON du.id = bcr.decided_by_id
              WHERE bcr.id = :id AND bcr.tenant_id = :t',
            ['id' => $id, 't' => $tenantId]
        );

        return $row ?? throw HttpException::notFound('Beat change request');
    }

    private function present(array $row): array
    {
        return Presenter::row($row);
    }
}
