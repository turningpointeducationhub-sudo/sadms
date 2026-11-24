<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Money;
use App\Support\Uuid;

/**
 * P28d — loading confirmation before dispatch (design work/P28d_loading_confirmation_design/DESIGN_P28d.md, owner
 * decisions 2026-10-22).
 *
 *  - A loading check is one physical count of a PLANNED plan by a Super Admin: MATCHED (every planned line loaded as
 *    planned) or SHORT. It writes only vehicle_plan_loading_checks / _lines and one audit row: never stock, orders,
 *    order items, invoices, payments or reservations. Checks are never edited or deleted; a newer check, a reopen, a plan
 *    edit or a plan cancel supersedes the active one, and every earlier check stays in the history.
 *  - A check APPLIES to the plan only while (1) it is the plan's active check, (2) the plan's content_version is the one it
 *    was taken on, (3) the content fingerprint recomputed now equals the one it stored, and (4) no member order has been
 *    cancelled, rejected or deleted since. applicability() answers this for the screen (no locks) and assertForDispatch()
 *    answers it inside the dispatch transaction, after the plan row and the member order rows are locked.
 *  - Order-side changes (a field or office cancel, a closure or delivery on a re-planned member) never take the plan lock
 *    (lock order plan → orders → products must not invert), so they write nothing here: they change (3) or (4), and the
 *    next read shows the check as "recheck required", never as the current Matched check.
 *  - Emergency bypass (owner decision 3): a window in loading_gate_bypass_windows, written only by the server tool
 *    tools/7b_loading_bypass.sh, never by this application. It lifts only the loading-check requirement for a dispatch
 *    that asks for it explicitly; every other dispatch safeguard is unchanged. It is never used over a counted shortage.
 */
final class TripLoadingService
{
    /** Order statuses that make a member order no longer part of what the vehicle can carry. */
    private const GONE_STATUSES = ['CANCELLED', 'REJECTED'];

    private const SUPERSEDED_TEXT = [
        'NEWER_CHECK' => 'replaced by a newer loading check',
        'PLAN_REOPENED' => 'the plan was reopened to Draft',
        'PLAN_EDITED' => 'the plan was edited',
        'PLAN_CANCELLED' => 'the plan was cancelled',
    ];

    // =================================================================================================================
    // Gate and bypass (read only)
    // =================================================================================================================

    /** The loading gate's go-live (UTC), or null when the gate is not live (or M14 is not applied). */
    public static function gateGoLiveAt(): ?string
    {
        try {
            $v = Database::scalar('SELECT loading_gate_go_live_at FROM trip_reconciliation_control WHERE id = 1');
        } catch (\PDOException $e) {
            if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
                throw $e;
            }

            return null;
        }

        return $v === null || $v === false ? null : (string) $v;
    }

    /** The emergency bypass window in force right now (database clock), or null. Expiry needs no write: it is a time. */
    public static function activeBypass(bool $lockShared = false): ?array
    {
        try {
            $row = Database::selectOne(
                'SELECT id, enabled_at, expires_at, reason, authorised_by, authorisation_ref FROM loading_gate_bypass_windows
                  WHERE ended_at IS NULL AND enabled_at <= UTC_TIMESTAMP(3) AND expires_at > UTC_TIMESTAMP(3)
                  ORDER BY enabled_at DESC LIMIT 1' . ($lockShared ? ' LOCK IN SHARE MODE' : '')
            );
        } catch (\PDOException $e) {
            if ($e->getCode() !== '42S02') {
                throw $e;
            }

            return null;
        }

        return $row;
    }

    // =================================================================================================================
    // Read model: GET /vehicle-plans/{id}/loading-checks
    // =================================================================================================================

    public static function state(string $planId): array
    {
        $tenantId = Auth::tenantId();
        $plan = Database::selectOne('SELECT * FROM vehicle_plans WHERE id = :p AND tenant_id = :t AND deleted_at IS NULL', ['p' => $planId, 't' => $tenantId]);
        if ($plan === null) {
            throw HttpException::notFound('Vehicle plan');
        }

        return self::present($plan, $tenantId);
    }

    private static function present(array $plan, string $tenantId, bool $replayed = false): array
    {
        $planId = (string) $plan['id'];
        $checks = Database::select(
            'SELECT c.*, u.name AS checked_by_name FROM vehicle_plan_loading_checks c LEFT JOIN users u ON u.id = c.checked_by_user_id
              WHERE c.vehicle_plan_id = :p AND c.tenant_id = :t ORDER BY c.check_no DESC',
            ['p' => $planId, 't' => $tenantId]
        );
        $linesByCheck = [];
        if ($checks !== []) {
            $ids = array_column($checks, 'id');
            $in = implode(',', array_fill(0, count($ids), '?'));
            foreach (Database::select(
                "SELECT l.*, oi.product_name, o.order_number FROM vehicle_plan_loading_check_lines l
                   JOIN order_items oi ON oi.id = l.order_item_id JOIN orders o ON o.id = l.order_id
                  WHERE l.check_id IN ($in) ORDER BY o.order_number, oi.product_name", $ids) as $l) {
                $linesByCheck[$l['check_id']][] = $l;
            }
        }

        $current = self::currentLines($planId, $tenantId);
        $status = (string) $plan['status'];
        $active = null;
        foreach ($checks as $c) {
            if ((int) ($c['active_marker'] ?? 0) === 1) {
                $active = $c;
            }
        }
        $applicability = $active === null ? null : self::applicability($plan, $active, $linesByCheck[$active['id']] ?? [], $current);

        $gateLive = self::gateGoLiveAt();
        $bypass = self::activeBypass();
        $dispatchable = $status === 'PLANNED' && $applicability !== null && $applicability['valid'];

        $present = static function (array $c) use ($linesByCheck): array {
            $lines = $linesByCheck[$c['id']] ?? [];

            return [
                'id' => $c['id'],
                'checkNo' => (int) $c['check_no'],
                'label' => 'LC-' . (int) $c['check_no'],
                'result' => $c['result'],
                'checkedAt' => $c['checked_at'],
                'checkedByName' => $c['checked_by_name'],
                'note' => $c['note'],
                'planContentVersion' => (int) $c['plan_content_version'],
                'active' => (int) ($c['active_marker'] ?? 0) === 1,
                'supersededAt' => $c['superseded_at'],
                'supersededReason' => $c['superseded_reason'],
                'supersededText' => $c['superseded_reason'] === null ? null : (self::SUPERSEDED_TEXT[$c['superseded_reason']] ?? $c['superseded_reason']),
                'usedForDispatchAt' => $c['used_for_dispatch_at'],
                'shortLines' => array_values(array_map(static fn (array $l): array => [
                    'orderNumber' => $l['order_number'], 'productName' => $l['product_name'], 'unit' => $l['unit_code'],
                    'plannedQty' => Money::toFloat((string) $l['planned_qty']), 'loadedQty' => Money::toFloat((string) $l['loaded_qty']),
                ], array_filter($lines, static fn (array $l): bool => Money::compare((string) $l['loaded_qty'], (string) $l['planned_qty']) < 0))),
                'lineCount' => count($lines),
            ];
        };

        return [
            'planId' => $planId,
            'planNumber' => $plan['plan_number'],
            'planStatus' => $status,
            'contentVersion' => (int) ($plan['content_version'] ?? 0),
            'gate' => ['live' => $gateLive !== null, 'goLiveAt' => $gateLive],
            'bypass' => $bypass === null ? null : [
                'id' => $bypass['id'], 'enabledAt' => $bypass['enabled_at'], 'expiresAt' => $bypass['expires_at'],
                'reason' => $bypass['reason'], 'authorisedBy' => $bypass['authorised_by'],
            ],
            'canRecordCheck' => $status === 'PLANNED' && self::goneMembers($current) === [],
            'goneOrders' => self::goneMembers($current),
            'lines' => array_values(array_map(static fn (array $l): array => [
                'vehiclePlanOrderItemId' => $l['vpoi_id'], 'orderId' => $l['order_id'], 'orderNumber' => $l['order_number'],
                'retailerName' => $l['retailer_name'], 'productName' => $l['product_name'], 'sku' => $l['sku'], 'unit' => $l['unit_code'],
                'unitDecimals' => self::decimals($l), 'plannedQty' => Money::toFloat((string) $l['planned_qty']),
            ], array_filter($current, static fn (array $l): bool => $l['vpoi_id'] !== null))),
            'activeCheck' => $active === null ? null : $present($active) + ['applies' => $applicability['valid'], 'reasons' => $applicability['reasons']],
            'dispatchable' => $dispatchable,
            'dispatchRequiresCheck' => $gateLive !== null,
            'dispatchBlockedReason' => $status !== 'PLANNED' ? null : ($dispatchable ? null : self::blockedReason($active, $applicability, $checks !== [])),
            'history' => array_map($present, $checks),
            'evidence' => self::evidence($plan),
            'replayed' => $replayed,
        ];
    }

    private static function blockedReason(?array $active, ?array $applicability, bool $hasHistory): string
    {
        if ($active === null) {
            // Earlier checks stay in the history after a reopen or a recount; none of them is current any more.
            return $hasHistory
                ? 'No current valid loading check. Confirm loaded quantities again before dispatch.'
                : 'Confirm loaded quantities first: no loading check has been recorded for this plan.';
        }

        return implode(' ', $applicability['reasons'] ?? []) . ' Check loading again before dispatch.';
    }

    /** What the trip records about loading, for the plan screen and the trip reconciliation read model. */
    public static function evidence(array $plan): array
    {
        $ev = $plan['loading_evidence'] ?? null;
        if ($ev === 'CONFIRMED' && !empty($plan['dispatch_loading_check_id'])) {
            $c = Database::selectOne(
                'SELECT c.check_no, c.checked_at, u.name FROM vehicle_plan_loading_checks c LEFT JOIN users u ON u.id = c.checked_by_user_id WHERE c.id = :id',
                ['id' => $plan['dispatch_loading_check_id']]
            );

            return ['evidence' => 'CONFIRMED', 'checkLabel' => 'LC-' . (int) ($c['check_no'] ?? 0), 'checkedAt' => $c['checked_at'] ?? null,
                'checkedByName' => $c['name'] ?? null,
                'label' => 'Loaded: confirmed LC-' . (int) ($c['check_no'] ?? 0) . ' by ' . ($c['name'] ?? '—') . ' — every line as planned'];
        }
        if ($ev === 'EMERGENCY_BYPASS') {
            return ['evidence' => 'EMERGENCY_BYPASS', 'label' => 'Loading not verified — emergency bypass'];
        }
        if (($plan['dispatched_at'] ?? null) !== null) {
            return ['evidence' => 'NOT_RECORDED', 'label' => 'Loading not recorded (dispatched before loading confirmation started)'];
        }

        return ['evidence' => 'NOT_DISPATCHED', 'label' => 'Planned quantities — loading is checked before dispatch'];
    }

    // =================================================================================================================
    // Record a loading check: POST /vehicle-plans/{id}/loading-checks
    // =================================================================================================================

    /**
     * @param array{idempotencyKey:string,basedOnContentVersion:int|string,note?:?string,lines:list<array{vehiclePlanOrderItemId:string,loadedQty:mixed}>} $data
     */
    public static function recordCheck(string $planId, array $data): array
    {
        $tenantId = Auth::tenantId();
        $userId = Auth::id();
        $key = (string) $data['idempotencyKey'];
        $note = isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null;
        $sent = [];
        foreach ($data['lines'] as $i => $l) {
            $id = (string) ($l['vehiclePlanOrderItemId'] ?? '');
            $raw = is_string($l['loadedQty'] ?? null) || is_int($l['loadedQty'] ?? null) || is_float($l['loadedQty'] ?? null) ? trim((string) $l['loadedQty']) : '';
            if ($id === '' || isset($sent[$id])) {
                throw HttpException::validation(["lines.$i" => ['Each planned line must appear exactly once.']], 'Each planned line must appear exactly once.');
            }
            if (preg_match('/^\d+(\.\d+)?$/', $raw) !== 1) {
                throw HttpException::validation(["lines.$i.loadedQty" => ['Enter the loaded quantity as a number (0 or more).']], 'Enter the loaded quantity as a number (0 or more).');
            }
            $sent[$id] = $raw;
        }
        ksort($sent);
        $requestFp = hash('sha256', json_encode(['plan' => $planId, 'v' => (int) $data['basedOnContentVersion'], 'note' => $note,
            'lines' => array_map(static fn (string $q): string => Money::round($q, 3), $sent)]));

        for ($attempt = 1; ; $attempt++) {
            try {
                return self::attemptRecord($planId, $tenantId, $userId, $key, $note, $sent, $requestFp, $data);
            } catch (\PDOException $e) {
                if (!self::isTransient($e) || $attempt >= 3) {
                    if (self::isTransient($e)) {
                        throw HttpException::conflict('The loading check could not be saved because of a temporary database conflict. Please try again.');
                    }
                    throw $e;
                }
                usleep(50_000 * $attempt);
            }
        }
    }

    private static function attemptRecord(string $planId, string $tenantId, string $userId, string $key, ?string $note, array $sent, string $requestFp, array $data): array
    {
        return Database::transaction(function () use ($planId, $tenantId, $userId, $key, $note, $sent, $requestFp, $data): array {
            $plan = Database::lockRow('vehicle_plans', $planId, $tenantId);
            if ($plan === null || $plan['deleted_at'] !== null) {
                throw HttpException::notFound('Vehicle plan');
            }

            // Replay before any state check (a retry after the plan moved on still gets its original answer).
            $prior = Database::selectOne('SELECT * FROM vehicle_plan_loading_checks WHERE tenant_id = :t AND idempotency_key = :k', ['t' => $tenantId, 'k' => $key]);
            if ($prior !== null) {
                if ($prior['vehicle_plan_id'] !== $planId || $prior['request_fingerprint'] !== $requestFp) {
                    throw HttpException::conflict('This request key was already used for a different loading check. Reload the page and count again.');
                }

                return self::present($plan, $tenantId, true);
            }

            if ($plan['status'] !== 'PLANNED') {
                throw HttpException::conflict('Loading can be checked only while the plan is PLANNED (this plan is ' . strtolower((string) $plan['status']) . ').');
            }
            if ((int) $data['basedOnContentVersion'] !== (int) $plan['content_version']) {
                throw HttpException::conflict('The plan changed while loading was being counted. Reload the plan and count again.');
            }

            // Same lock order as dispatch: plan row (above), then member order rows by id.
            self::lockMemberOrders($planId, $tenantId);
            $current = self::currentLines($planId, $tenantId);
            $gone = self::goneMembers($current);
            if ($gone !== []) {
                throw HttpException::conflict('Order ' . implode(', ', $gone) . ' on this plan is cancelled. Reopen the plan to Draft and remove it, then check loading.');
            }
            $planned = array_filter($current, static fn (array $l): bool => $l['vpoi_id'] !== null);
            $byId = array_column($planned, null, 'vpoi_id');
            if ($byId === []) {
                throw HttpException::businessRule('lines', 'This plan has no planned lines to check.');
            }
            $missing = array_diff(array_keys($byId), array_keys($sent));
            $extra = array_diff(array_keys($sent), array_keys($byId));
            if ($missing !== [] || $extra !== []) {
                throw HttpException::validation(['lines' => ['Every planned line must be counted exactly once, and only those lines.']],
                    'The lines sent do not match the plan as it is now. Reload the plan and count again.');
            }

            $result = 'MATCHED';
            foreach ($sent as $id => $qty) {
                $l = $byId[$id];
                $dec = self::decimals($l);
                if (!TripStockReconciliationService::fitsDecimals($qty, $dec)) {
                    throw HttpException::validation(['lines' => ["{$l['product_name']}: {$l['unit_code']} allows at most $dec decimal place(s)."]],
                        "{$l['product_name']}: {$l['unit_code']} allows at most $dec decimal place(s).");
                }
                $cmp = Money::compare($qty, (string) $l['planned_qty']);
                if ($cmp > 0) {
                    throw HttpException::businessRule('lines', "{$l['product_name']} ({$l['order_number']}): more than planned was entered. Load only the planned quantity.");
                }
                if ($cmp < 0) {
                    $result = 'SHORT';
                }
            }

            $now = (string) Database::scalar('SELECT UTC_TIMESTAMP(3)');
            Database::run(
                "UPDATE vehicle_plan_loading_checks SET superseded_at = :n, superseded_reason = 'NEWER_CHECK', active_marker = NULL
                  WHERE vehicle_plan_id = :p AND active_marker = 1", ['n' => $now, 'p' => $planId]
            );
            $no = (int) Database::scalar('SELECT COALESCE(MAX(check_no), 0) + 1 FROM vehicle_plan_loading_checks WHERE vehicle_plan_id = :p', ['p' => $planId]);
            $checkId = Uuid::v4();
            Database::insert('vehicle_plan_loading_checks', [
                'id' => $checkId, 'tenant_id' => $tenantId, 'vehicle_plan_id' => $planId, 'check_no' => $no, 'result' => $result,
                'plan_content_version' => (int) $plan['content_version'], 'content_fingerprint' => self::fingerprint($plan, $current),
                'godown_id' => $plan['godown_id'], 'note' => $note, 'checked_by_user_id' => $userId, 'checked_at' => $now,
                'active_marker' => 1, 'idempotency_key' => $key, 'request_fingerprint' => $requestFp,
            ]);
            $short = [];
            foreach ($sent as $id => $qty) {
                $l = $byId[$id];
                Database::insert('vehicle_plan_loading_check_lines', [
                    'id' => Uuid::v4(), 'check_id' => $checkId, 'vehicle_plan_order_item_id' => $id, 'vehicle_plan_order_id' => $l['vpo_id'],
                    'order_id' => $l['order_id'], 'order_item_id' => $l['order_item_id'], 'product_id' => $l['product_id'],
                    'unit_code' => $l['unit_code'], 'planned_qty' => $l['planned_qty'], 'loaded_qty' => $qty,
                ]);
                if (Money::compare($qty, (string) $l['planned_qty']) < 0) {
                    $short[] = ['order' => $l['order_number'], 'product' => $l['product_name'], 'unit' => $l['unit_code'], 'planned' => (string) $l['planned_qty'], 'loaded' => $qty];
                }
            }
            Audit::record('trip_loading_checked', 'vehicle_plan', $planId,
                'Loading check LC-' . $no . ' on ' . $plan['plan_number'] . ': ' . ($result === 'MATCHED' ? 'every line as planned' : count($short) . ' line(s) short'),
                ['checkId' => $checkId, 'result' => $result, 'contentVersion' => (int) $plan['content_version'], 'short' => $short]);

            return self::present(Database::selectOne('SELECT * FROM vehicle_plans WHERE id = :p', ['p' => $planId]), $tenantId);
        });
    }

    // =================================================================================================================
    // Dispatch (called by VehiclePlanService::attemptDispatch inside its transaction, plan + member orders locked)
    // =================================================================================================================

    /**
     * Decides what dispatch records about loading, or refuses. Writes only: the check's used_for_dispatch_at, and — for an
     * emergency-bypass dispatch — one row in the P28b control log plus an audit row. Never stock, orders or invoices.
     *
     * @return array{evidence:string,checkId:?string,bypassWindowId:?string,label:string}
     */
    public static function decideForDispatch(array $plan, string $tenantId, ?string $checkId, bool $emergencyBypass): array
    {
        $planId = (string) $plan['id'];
        $current = self::currentLines($planId, $tenantId);

        if ($checkId !== null) {
            $check = Database::selectOne('SELECT * FROM vehicle_plan_loading_checks WHERE id = :c AND tenant_id = :t AND vehicle_plan_id = :p',
                ['c' => $checkId, 't' => $tenantId, 'p' => $planId]);
            if ($check === null) {
                throw HttpException::conflict('The loading check sent with this dispatch does not belong to this plan. Reload the plan.');
            }
            $lines = Database::select('SELECT * FROM vehicle_plan_loading_check_lines WHERE check_id = :c', ['c' => $checkId]);
            $a = self::applicability($plan, $check, $lines, $current);
            if (!$a['valid']) {
                throw HttpException::conflict('Dispatch refused: ' . implode(' ', $a['reasons']) . ' Check loading again, then dispatch.');
            }
            Database::run('UPDATE vehicle_plan_loading_checks SET used_for_dispatch_at = UTC_TIMESTAMP(3) WHERE id = :c AND used_for_dispatch_at IS NULL', ['c' => $checkId]);

            return ['evidence' => 'CONFIRMED', 'checkId' => $checkId, 'bypassWindowId' => null, 'label' => 'LC-' . (int) $check['check_no']];
        }

        if ($emergencyBypass) {
            $window = self::activeBypass(true);
            if ($window === null) {
                throw HttpException::conflict('Dispatch refused: no emergency bypass is in force (it is off, or it has expired). Confirm loaded quantities first.');
            }
            $active = Database::selectOne('SELECT * FROM vehicle_plan_loading_checks WHERE vehicle_plan_id = :p AND active_marker = 1', ['p' => $planId]);
            if ($active !== null && $active['result'] === 'SHORT') {
                $lines = Database::select('SELECT * FROM vehicle_plan_loading_check_lines WHERE check_id = :c', ['c' => $active['id']]);
                $a = self::applicability($plan, $active, $lines, $current, true);
                if ($a['valid']) {
                    throw HttpException::conflict('Dispatch refused: loading check LC-' . (int) $active['check_no'] . ' counted a shortage on this plan as it is now. '
                        . 'The emergency bypass does not override a counted shortage: wait for the goods or change the plan.');
                }
            }
            $user = (string) (Database::scalar('SELECT name FROM users WHERE id = :u', ['u' => Auth::id()]) ?? Auth::id());
            // Recording the use is part of the bypass: if this insert fails, the whole dispatch rolls back.
            Database::insert('trip_reconciliation_control_log', [
                    'field' => 'loading_bypass_used', 'old_value' => substr((string) $window['id'], 0, 36), 'new_value' => substr((string) $plan['plan_number'], 0, 40),
                    'note' => mb_substr('Dispatch of ' . $plan['plan_number'] . ' without a loading check under emergency bypass window ' . $window['id']
                        . ' (expires ' . $window['expires_at'] . ' UTC; authorised by ' . $window['authorised_by'] . '; reason: ' . $window['reason'] . ')', 0, 500),
                    'changed_via' => mb_substr('app dispatch by ' . $user, 0, 80),
            ]);
            Audit::record('trip_loading_bypassed', 'vehicle_plan', $planId,
                'Dispatched ' . $plan['plan_number'] . ' without a loading check — emergency bypass (window ' . $window['id'] . ')',
                ['windowId' => $window['id'], 'expiresAt' => $window['expires_at'], 'reason' => $window['reason'], 'authorisedBy' => $window['authorised_by']]);

            return ['evidence' => 'EMERGENCY_BYPASS', 'checkId' => null, 'bypassWindowId' => (string) $window['id'], 'label' => 'emergency bypass'];
        }

        if (self::gateGoLiveAt() !== null) {
            $bypass = self::activeBypass();
            throw HttpException::conflict('Confirm loaded quantities first: this plan has no current Matched loading check.'
                . ($bypass !== null ? ' (An emergency bypass is in force until ' . $bypass['expires_at'] . ' UTC; dispatching under it must be chosen explicitly.)' : '')
                . ' If this page was opened before loading confirmation started, reload it.');
        }

        return ['evidence' => 'NOT_RECORDED', 'checkId' => null, 'bypassWindowId' => null, 'label' => 'not recorded'];
    }

    // =================================================================================================================
    // Shared helpers
    // =================================================================================================================

    /**
     * Does $check apply to the plan as it is now? Pure over the rows given (no locks of its own).
     *
     * @return array{valid:bool,reasons:list<string>}
     */
    public static function applicability(array $plan, array $check, array $checkLines, array $current, bool $ignoreResult = false): array
    {
        $label = 'LC-' . (int) $check['check_no'];
        $reasons = [];
        if ((int) ($check['active_marker'] ?? 0) !== 1) {
            $reasons[] = "$label is no longer the current loading check (" . (self::SUPERSEDED_TEXT[$check['superseded_reason']] ?? 'superseded') . ').';

            return ['valid' => false, 'reasons' => $reasons];
        }
        if (!$ignoreResult && $check['result'] !== 'MATCHED') {
            $short = [];
            foreach ($checkLines as $l) {
                if (Money::compare((string) $l['loaded_qty'], (string) $l['planned_qty']) < 0) {
                    $name = (string) (Database::scalar('SELECT product_name FROM order_items WHERE id = :i', ['i' => $l['order_item_id']]) ?? 'a product');
                    $short[] = $name . ' ' . self::fmt((string) $l['loaded_qty']) . ' of ' . self::fmt((string) $l['planned_qty']) . ' ' . $l['unit_code'];
                }
            }
            $reasons[] = "$label is short (" . implode('; ', $short) . ').';
        }
        $gone = self::goneMembers($current);
        if ($gone !== []) {
            $reasons[] = "$label is no longer valid: order " . implode(', ', $gone) . ' was cancelled after loading was confirmed. Reopen the plan to Draft and remove it.';
        }
        if ((int) $check['plan_content_version'] !== (int) ($plan['content_version'] ?? 0)) {
            $reasons[] = "The plan changed after loading was confirmed ($label).";
        } elseif ($gone === [] && !hash_equals((string) $check['content_fingerprint'], self::fingerprint($plan, $current))) {
            $reasons[] = "Planned or remaining quantities changed after loading was confirmed ($label).";
        }

        return ['valid' => $reasons === [], 'reasons' => $reasons];
    }

    /**
     * The plan's active membership lines as they are now: one row per planned line (vehicle_plan_order_items), plus a row
     * with vpoi_id NULL for a membership without planned lines. Includes each line's exact remaining quantity.
     */
    private static function currentLines(string $planId, string $tenantId): array
    {
        $rows = Database::select(
            "SELECT vpo.id AS vpo_id, vpo.order_id, o.order_number, o.status AS order_status, o.deleted_at AS order_deleted_at,
                    COALESCE(vpo.retailer_name, r.shop_name) AS retailer_name,
                    vpoi.id AS vpoi_id, vpoi.order_item_id, vpoi.planned_qty, oi.product_id, oi.product_name, oi.sku, oi.unit_code, oi.quantity AS ordered_qty,
                    (SELECT MIN(u.decimal_places) FROM units u WHERE u.tenant_id = vpo.tenant_id AND u.code = oi.unit_code AND u.deleted_at IS NULL) AS decimal_places
               FROM vehicle_plan_orders vpo
               JOIN orders o ON o.id = vpo.order_id
               LEFT JOIN retailers r ON r.id = o.retailer_id
               LEFT JOIN vehicle_plan_order_items vpoi ON vpoi.vehicle_plan_order_id = vpo.id AND vpoi.tenant_id = vpo.tenant_id
               LEFT JOIN order_items oi ON oi.id = vpoi.order_item_id
              WHERE vpo.vehicle_plan_id = :p AND vpo.tenant_id = :t AND vpo.removed_at IS NULL
              ORDER BY vpo.id, vpoi.order_item_id",
            ['p' => $planId, 't' => $tenantId]
        );
        $itemIds = array_values(array_filter(array_column($rows, 'order_item_id')));
        $remaining = $itemIds === [] ? [] : RemainingQuantityService::forOrderItemsExact($itemIds);
        foreach ($rows as &$r) {
            $r['remaining_qty'] = $r['order_item_id'] === null ? null : (string) ($remaining[$r['order_item_id']]['remainingQty'] ?? '0');
        }
        unset($r);

        return $rows;
    }

    /** sha256 over what the vehicle carries: vehicle, godown and every active planned line with its quantities. */
    private static function fingerprint(array $plan, array $current): string
    {
        $q = static fn (?string $v): ?string => $v === null ? null : Money::round($v, 3);
        $lines = array_map(static fn (array $l): array => [$l['vpo_id'], $l['order_id'], $l['order_item_id'], $l['product_id'], $l['unit_code'],
            $q($l['planned_qty']), $q($l['ordered_qty']), $q($l['remaining_qty'])], $current);
        usort($lines, static fn (array $a, array $b): int => strcmp(implode('|', array_map('strval', $a)), implode('|', array_map('strval', $b))));

        return hash('sha256', json_encode(['vehicle' => $plan['vehicle_id'], 'godown' => $plan['godown_id'], 'lines' => $lines]));
    }

    /** @return list<string> order numbers of members that are cancelled, rejected or deleted */
    private static function goneMembers(array $current): array
    {
        $gone = [];
        foreach ($current as $l) {
            if (in_array($l['order_status'], self::GONE_STATUSES, true) || $l['order_deleted_at'] !== null) {
                $gone[$l['order_number']] = true;
            }
        }

        return array_keys($gone);
    }

    /** Member order rows locked exactly like attemptDispatch() does: ids first, then one id-ascending FOR UPDATE. */
    private static function lockMemberOrders(string $planId, string $tenantId): void
    {
        $orderIds = array_column(Database::select(
            'SELECT order_id FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND tenant_id = :t AND removed_at IS NULL',
            ['p' => $planId, 't' => $tenantId]
        ), 'order_id');
        if ($orderIds === []) {
            return;
        }
        sort($orderIds, SORT_STRING);
        $in = implode(',', array_fill(0, count($orderIds), '?'));
        Database::select("SELECT id FROM orders WHERE id IN ($in) AND tenant_id = ? ORDER BY id ASC FOR UPDATE", array_merge($orderIds, [$tenantId]));
    }

    /** Same transient set as VehiclePlanService::isTransientDeadlock(): the whole attempt rolled back, so a retry is safe. */
    private static function isTransient(\PDOException $e): bool
    {
        $c = $e->errorInfo[1] ?? null;

        return $e->getCode() === '40001' || $c === 1213 || $c === 1205 || $c === 1020;
    }

    private static function decimals(array $l): int
    {
        return $l['decimal_places'] === null ? 3 : max(0, min(3, (int) $l['decimal_places']));
    }

    private static function fmt(string $v): string
    {
        $s = rtrim(rtrim(Money::round($v, 3), '0'), '.');

        return $s === '' ? '0' : $s;
    }
}
