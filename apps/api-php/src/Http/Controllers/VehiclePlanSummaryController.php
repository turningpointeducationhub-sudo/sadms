<?php declare(strict_types=1);

namespace App\Http\Controllers;

// Scoped exactly like OrderExportController's own require — loaded only when
// this specific report/export endpoint is hit, so no other request pays for
// phpspreadsheet, and the hand-rolled PSR-4 autoloader elsewhere is untouched.
require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Domain\VehiclePlanSnapshotReadService;
use App\Support\Clock;
use App\Support\Money;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Vehicle Plan Summary — a date-wise operational report over Vehicle Plans
 * and the orders/items riding on them.
 *
 * Entirely read-only and entirely additive: nothing here writes to
 * vehicle_plans, vehicle_plan_orders, orders, order_items, delivery_events,
 * or any Phase 7 partial-delivery table, and VehiclePlanService is never
 * called. Every plan-level field (driver_name/driver_phone/
 * vehicle_registration_number/vehicle_type/dispatch_location_name) is read
 * straight off the historical snapshot columns VehiclePlanController's own
 * list/detail views already trust — this file never joins vehicles,
 * drivers, or godowns at all, only vehicle_plans + vehicle_plan_orders +
 * orders + order_items + retailers + vehicle_plan_stops.
 *
 * The date filter is vehicle_plans.plan_date — a plain DATE column, never a
 * UTC timestamp — so "Today"/"Yesterday"/custom-range comparisons need no
 * timezone conversion at all (see Clock's own doc comment for why that
 * distinction matters elsewhere in this codebase: order_date and
 * dispatched_at/completed_at are UTC DATETIMEs and would need CONVERT_TZ,
 * plan_date is not one of those columns). from/to are both inclusive via a
 * plain BETWEEN, matching the brief directly.
 *
 * All statuses are included unless the caller explicitly passes ?status= —
 * this deliberately does not default to OrderFilter's "fulfilled" subset,
 * because a DRAFT/CANCELLED plan is still an operational fact a manager may
 * need on this report.
 */
final class VehiclePlanSummaryController
{
    /** Rejected outright, never silently truncated — same discipline as OrderExportController::MAX_ORDERS. */
    private const MAX_PLANS = 3000;

    /** Bounds how wide a single query can be asked to scan. */
    private const MAX_RANGE_DAYS = 366;

    private const STATUSES = ['DRAFT', 'PLANNED', 'DISPATCHED', 'COMPLETED', 'CANCELLED'];

    private const HEADER_FILL = 'D9E2F3';

    /** P37 — shown wherever an order has no invoice yet (never an invented number, never blank). */
    private const NO_INVOICE_TEXT = 'Not generated';

    /** P37 — most plans one single-vehicle summary may carry (one sheet block per plan). */
    private const MAX_VEHICLE_PLANS = 400;

    /** One worksheet per plan, so a long range is refused rather than producing hundreds of sheets. */
    private const MAX_CLIENT_REPORT_PLANS = 100;

    /**
     * A Client Report sheet with at most this many product columns prints one
     * page wide; with more, Excel paginates horizontally at 100% scale and
     * repeats SR. NO.–SHOP NAME (columns A:D) on every page instead of
     * shrinking the text.
     */
    private const CLIENT_XLSX_FIT_PRODUCTS = 6;

    /** A4 landscape width inside 0.3" side margins in screen pixels (96 dpi): ~1065 px measured in a LibreOffice print, less ~3% for renderer differences. */
    private const PRINT_PAGE_WIDTH_PX = 1030;

    /** Fixed print scale for sheets too wide for one readable page: about 8 pt text from the 11 pt sheet font. */
    private const PRINT_SCALE = 75;

    /** A sheet that fits one page wide at this scale or larger is printed one page wide. */
    private const PRINT_MIN_FIT_SCALE = 80;

    /** Short report notes, shared by the JSON (on-screen/print) and XLSX outputs so the wording never drifts. */
    private const CLIENT_REPORT_NOTES = [
        'Each product column is this trip\'s planned quantity of that product, in the unit shown; different products and units are never added together.',
        'BILL AMT. is the full order value (order total), not an invoice total, and is not prorated for orders split across trips.',
        'INVOICE NO. is the GST invoice (INV/...) issued for the order at dispatch; "Not generated" means no invoice has been issued yet (saving a plan never creates one). A re-planned order keeps its original invoice.',
        'CASH, ONLINE, BALANCE, TOTAL and REMARK are left blank for entry at collection.',
    ];

    /** Added to a plan's notes only when it carries an order that is also on another trip. */
    private const CLIENT_REPORT_SPLIT_NOTE = '† Order split across trips: its BILL AMT. is the full order value and also appears on its other trip(s), so the BILL AMT. total is not this trip\'s billed value or collection target.';

    public function summary(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');

        Response::json($this->buildReport($request));
    }

    public function export(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');

        ['spreadsheet' => $spreadsheet, 'filename' => $filename] = $this->buildWorkbook($request);

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0');

        // Streamed straight to the response — no temp file, nothing to clean
        // up on either the success or the error path.
        $writer = new Xlsx($spreadsheet);
        $writer->save('php://output');
        exit;
    }

    /**
     * Order Details, on screen: the Client Report (one row per order per
     * plan) plus the unchanged Detailed Items rows. Same filters, same
     * read-only guarantees as summary().
     */
    public function orderDetails(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');

        Response::json($this->buildOrderDetails($request));
    }

    /**
     * Client Report as its own workbook — deliberately NOT a third sheet on
     * export(), whose two-sheet workbook is an established contract.
     */
    public function clientReportExport(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');

        ['spreadsheet' => $spreadsheet, 'filename' => $filename] = $this->buildClientReportWorkbook($request);

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0');

        $writer = new Xlsx($spreadsheet);
        $writer->save('php://output');
        exit;
    }


    /**
     * P37 — ONE vehicle's summary as its own workbook (same Xlsx writer/headers as the other exports). Requires
     * vehicleId; the Plan/Trip Date range (from/to, vehicle_plans.plan_date — never an order date), status and an
     * optional planId narrow it. Reads every matching plan (not a page); read-only.
     */
    public function vehicleExport(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');

        ['spreadsheet' => $spreadsheet, 'filename' => $filename] = $this->buildVehicleWorkbook($request);

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0');

        $writer = new Xlsx($spreadsheet);
        $writer->save('php://output');
        exit;
    }

    // -----------------------------------------------------------------

    /**
     * The entire query/validation/workbook-assembly pipeline, with no HTTP
     * output or exit() — split out from export() precisely so this can be
     * called directly (e.g. via Reflection) in a test process without that
     * process dying, same reasoning as OrderExportController::buildWorkbook().
     *
     * 2026-09-24 — the second sheet ("Order Details") is now the combined,
     * date-wise Client Report table (one continuous sheet across every
     * matching plan/trip), NOT the old one-row-per-order-item layout. It
     * reuses clientReport() — the exact same per-plan data
     * `orderDetails()`/`clientReportExport()` already build from — so this
     * main export, the on-screen Order Details tab, and the separate Client
     * Report button can never disagree on a figure; only the arrangement
     * (one flattened sheet here, one sheet per plan there) differs.
     *
     * @return array{spreadsheet: Spreadsheet, filename: string, planCount: int}
     */
    private function buildWorkbook(Request $request): array
    {
        $filter = $this->resolveFilters($request);
        $plans = $this->planRows($filter);
        $this->guardPlanCount(count($plans));

        $tenantId = Auth::tenantId();
        $planIds = array_column($plans, 'id');
        $aggregates = $this->aggregatesByPlan($planIds);
        $stopCounts = $this->stopCountsByPlan($planIds);

        // Vehicle Planning Phase 7E3C3 — additive-only "Planned This Trip"
        // columns on the Summary sheet, via VehiclePlanSnapshotReadService,
        // the single shared authority for the legacy/snapshot membership
        // fallback rule. aggregatesByPlan() above is untouched and keeps
        // producing the ORIGINAL totals this report has always shown.
        $plannedTotals = VehiclePlanSnapshotReadService::totalsForPlans($planIds, $tenantId);

        // The whole Client Report read path (dynamic columns, per-order
        // rows, invoice numbers) — the SAME call orderDetails()'s own
        // buildOrderDetails() and clientReportExport() make, so all three
        // surfaces share one source of truth.
        ['columns' => $columns, 'plans' => $report] = $this->clientReport($filter, $plans);

        $spreadsheet = new Spreadsheet();
        self::buildSummarySheet($spreadsheet, $plans, $aggregates, $plannedTotals, $stopCounts, $filter['from'], $filter['to']);
        self::buildCombinedOrderDetailSheet($spreadsheet, $columns, $report, $filter['from'], $filter['to']);
        $spreadsheet->setActiveSheetIndex(0);

        // Exact format the brief specifies: same-day collapses to one date,
        // a real range spells out both ends with "_to_".
        $filename = $filter['from'] === $filter['to']
            ? sprintf('vehicle-plan-summary_%s.xlsx', $filter['from'])
            : sprintf('vehicle-plan-summary_%s_to_%s.xlsx', $filter['from'], $filter['to']);

        return ['spreadsheet' => $spreadsheet, 'filename' => $filename, 'planCount' => count($plans)];
    }

    private function buildReport(Request $request): array
    {
        $filter = $this->resolveFilters($request);
        $plans = $this->planRows($filter);
        $this->guardPlanCount(count($plans));

        $planIds = array_column($plans, 'id');
        $aggregates = $this->aggregatesByPlan($planIds);
        $stopCounts = $this->stopCountsByPlan($planIds);
        // Vehicle Planning Phase 7E3C3 — additive planned-trip totals, one
        // shared batched query, never rebuilt independently here. See
        // buildWorkbook()'s own identical call for the full reasoning.
        $plannedTotals = VehiclePlanSnapshotReadService::totalsForPlans($planIds, Auth::tenantId());

        $rows = [];
        $totals = [
            'plans' => 0, 'orders' => 0, 'stops' => 0, 'quantity' => 0.0, 'weightKg' => 0.0,
            'plannedTripQuantity' => 0.0, 'plannedTripWeightKg' => 0.0,
        ];

        foreach ($plans as $plan) {
            $agg = $aggregates[$plan['id']] ?? null;
            $orderCount = (int) ($agg['order_count'] ?? 0);
            $quantity = Money::toFloat((string) ($agg['total_quantity'] ?? '0'));
            $weightKg = Money::toFloat((string) ($agg['total_weight_kg'] ?? '0'));
            $stopCount = (int) ($stopCounts[$plan['id']] ?? 0);

            // A plan absent here has zero active memberships — the same
            // nullable-aggregate convention $agg above already relies on
            // (a plan with no active orders is likewise absent from
            // $aggregates), not a sign of a missing/buggy planned total.
            $planned = $plannedTotals[$plan['id']] ?? ['totalQuantity' => '0', 'totalWeightKg' => '0', 'totalVolumeLtr' => '0'];
            $plannedTripQuantity = Money::toFloat($planned['totalQuantity']);
            $plannedTripWeightKg = Money::toFloat($planned['totalWeightKg']);

            $totals['plans']++;
            $totals['orders'] += $orderCount;
            $totals['stops'] += $stopCount;
            $totals['quantity'] += $quantity;
            $totals['weightKg'] += $weightKg;
            $totals['plannedTripQuantity'] += $plannedTripQuantity;
            $totals['plannedTripWeightKg'] += $plannedTripWeightKg;

            $rows[] = [
                'planId' => $plan['id'],
                'vehicleId' => $plan['vehicle_id'],
                'planNumber' => $plan['plan_number'],
                'planDate' => $plan['plan_date'],
                'status' => $plan['status'],
                'vehicleRegistrationNumber' => $plan['vehicle_registration_number'],
                'vehicleType' => $plan['vehicle_type'],
                'driverName' => $plan['driver_name'],
                'driverPhone' => $plan['driver_phone'],
                'startingGodown' => $plan['dispatch_location_name'],
                'stopCount' => $stopCount,
                'orderCount' => $orderCount,
                'totalQuantity' => $quantity,
                'totalWeightKg' => $weightKg,
                'plannedTripQuantity' => $plannedTripQuantity,
                'plannedTripWeightKg' => $plannedTripWeightKg,
                'dispatchedAt' => $plan['dispatched_at'],
                'completedAt' => $plan['completed_at'],
            ];
        }

        return ['from' => $filter['from'], 'to' => $filter['to'], 'totals' => $totals, 'rows' => $rows];
    }

    private function guardPlanCount(int $count): void
    {
        if ($count > self::MAX_PLANS) {
            throw HttpException::businessRule(
                'to',
                sprintf(
                    'This range has %s vehicle plans, above the %s-plan report limit. Narrow the date range and try again.',
                    number_format($count),
                    number_format(self::MAX_PLANS)
                )
            );
        }
    }

    /**
     * @return array{from:string,to:string,where:list<string>,params:array<string,string>}
     */
    private function resolveFilters(Request $request): array
    {
        $data = Validator::validate($request->queryAll(), [
            'from' => 'required|date',
            'to' => 'required|date',
            'status' => 'nullable|in:' . implode(',', self::STATUSES),
            'vehicleId' => 'nullable|uuid',
            'driverId' => 'nullable|uuid',
            'planId' => 'nullable|uuid',
        ]);

        $from = date('Y-m-d', strtotime((string) $data['from']));
        $to = date('Y-m-d', strtotime((string) $data['to']));

        if ($from > $to) {
            throw HttpException::validation(['to' => ['To date must be on or after the from date.']]);
        }

        $days = (int) ((strtotime($to) - strtotime($from)) / 86400) + 1;
        if ($days > self::MAX_RANGE_DAYS) {
            throw HttpException::validation(['to' => ['Choose a range of at most ' . self::MAX_RANGE_DAYS . ' days.']]);
        }

        $where = ['vp.tenant_id = :t', 'vp.deleted_at IS NULL', 'vp.plan_date BETWEEN :from AND :to'];
        $params = ['t' => Auth::tenantId(), 'from' => $from, 'to' => $to];

        if (isset($data['status'])) {
            $where[] = 'vp.status = :status';
            $params['status'] = $data['status'];
        }
        if (isset($data['vehicleId'])) {
            $where[] = 'vp.vehicle_id = :vehicleId';
            $params['vehicleId'] = $data['vehicleId'];
        }
        if (isset($data['driverId'])) {
            $where[] = 'vp.driver_id = :driverId';
            $params['driverId'] = $data['driverId'];
        }
        if (isset($data['planId'])) {
            // P37 — narrow one vehicle's summary to a single plan; still inside the tenant, date and status filters above.
            $where[] = 'vp.id = :planId';
            $params['planId'] = $data['planId'];
        }

        return ['from' => $from, 'to' => $to, 'where' => $where, 'params' => $params];
    }

    /** @return list<array<string,mixed>> */
    private function planRows(array $filter): array
    {
        return Database::select(
            'SELECT id, vehicle_id, plan_number, plan_date, status, vehicle_registration_number, vehicle_type,
                    driver_name, driver_phone, dispatch_location_name, dispatched_at, completed_at
               FROM vehicle_plans vp
              WHERE ' . implode(' AND ', $filter['where']) . '
              ORDER BY vp.plan_date ASC, vp.plan_number ASC',
            $filter['params']
        );
    }

    /**
     * Order-count/quantity/weight aggregates, batched across the whole
     * result in one query — never one per plan, same discipline as
     * VehiclePlanController::batchAggregates(). Only ACTIVE
     * (removed_at IS NULL) order memberships count.
     *
     * @param list<string> $planIds
     * @return array<string,array<string,mixed>>
     */
    private function aggregatesByPlan(array $planIds): array
    {
        if ($planIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($planIds), '?'));

        $rows = Database::select(
            "SELECT vpo.vehicle_plan_id,
                    COUNT(DISTINCT vpo.order_id) AS order_count,
                    COALESCE(SUM(oi.quantity), 0) AS total_quantity,
                    COALESCE(SUM(oi.weight_kg), 0) AS total_weight_kg
               FROM vehicle_plan_orders vpo
               JOIN order_items oi ON oi.order_id = vpo.order_id
              WHERE vpo.vehicle_plan_id IN ($placeholders) AND vpo.removed_at IS NULL
              GROUP BY vpo.vehicle_plan_id",
            $planIds
        );

        $out = [];
        foreach ($rows as $row) {
            $out[$row['vehicle_plan_id']] = $row;
        }

        return $out;
    }

    /**
     * @param list<string> $planIds
     * @return array<string,int>
     */
    private function stopCountsByPlan(array $planIds): array
    {
        if ($planIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($planIds), '?'));

        $rows = Database::select(
            "SELECT vehicle_plan_id, COUNT(*) AS c FROM vehicle_plan_stops
              WHERE vehicle_plan_id IN ($placeholders)
              GROUP BY vehicle_plan_id",
            $planIds
        );

        $out = [];
        foreach ($rows as $row) {
            $out[$row['vehicle_plan_id']] = (int) $row['c'];
        }

        return $out;
    }

    /**
     * One order-item row per line, across every active membership in the
     * filtered plans — a single query, not one per plan/order/item.
     *
     * Vehicle Planning Phase 7E3C3 — additionally carries `vehicle_plan_order_id`
     * and the item's own possibly-null snapshot values (`vpoi_planned_qty`/
     * `vpoi_planned_weight_kg`) via one added LEFT JOIN, keyed by the
     * UNIQUE(vehicle_plan_order_id, order_item_id) constraint on
     * vehicle_plan_order_items — so this LEFT JOIN can never multiply a row.
     * This does NOT decide the final planned value on its own (a NULL here
     * is ambiguous between "legacy membership" and "snapshot-backed
     * membership that omitted this exact item") — withPlannedItemValues()
     * resolves that ambiguity afterwards via
     * VehiclePlanSnapshotReadService::membershipsWithSnapshots(), the
     * single shared per-membership fallback authority.
     *
     * @return list<array<string,mixed>>
     */
    private function itemDetailRows(array $filter): array
    {
        return Database::select(
            'SELECT vp.plan_number, vp.plan_date, vp.status AS plan_status,
                    vp.vehicle_registration_number, vp.driver_name,
                    vps.sequence_no AS stop_sequence,
                    vpo.id AS vehicle_plan_order_id,
                    vpo.retailer_name, vpo.retailer_code, r.phone AS retailer_phone,
                    vpo.area_name, vpo.delivery_address,
                    o.id AS order_id, o.order_number, o.status AS order_status, o.total_amount,
                    oi.product_id, oi.product_name, oi.sku, oi.unit_code, oi.quantity, oi.weight_kg,
                    vpoi.planned_qty AS vpoi_planned_qty, vpoi.planned_weight_kg AS vpoi_planned_weight_kg
               FROM vehicle_plan_orders vpo
               JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id
               JOIN orders o ON o.id = vpo.order_id
               JOIN order_items oi ON oi.order_id = o.id
               JOIN retailers r ON r.id = vpo.retailer_id
               LEFT JOIN vehicle_plan_stops vps ON vps.id = vpo.vehicle_plan_stop_id
               LEFT JOIN vehicle_plan_order_items vpoi ON vpoi.vehicle_plan_order_id = vpo.id AND vpoi.order_item_id = oi.id
              WHERE ' . implode(' AND ', $filter['where']) . " AND vpo.removed_at IS NULL
              ORDER BY vp.plan_date ASC, vp.plan_number ASC, vpo.sequence_no ASC, oi.id ASC",
            $filter['params']
        );
    }

    /**
     * Resolves each item-detail row's `planned_qty`/`planned_weight_kg` —
     * Vehicle Planning Phase 7E3C3's Option B rule, decided once per
     * membership via one batched call to
     * VehiclePlanSnapshotReadService::membershipsWithSnapshots() (never per
     * row, never rebuilt independently here):
     *
     *   membership has NO snapshot rows (legacy): planned = this row's own
     *   original oi.quantity/oi.weight_kg — never blank.
     *
     *   membership HAS snapshot rows: planned = this row's own
     *   vpoi_planned_qty/vpoi_planned_weight_kg (already LEFT JOINed in by
     *   itemDetailRows()) if present, else '0' — an omitted item is never
     *   backfilled from its own original quantity once its membership is
     *   known snapshot-backed; the original order_item row itself is still
     *   returned untouched (Option B: every original row is preserved).
     *
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>> same rows plus 'planned_qty'/'planned_weight_kg' string keys
     */
    private function withPlannedItemValues(array $items, string $tenantId): array
    {
        $membershipIds = array_values(array_unique(array_column($items, 'vehicle_plan_order_id')));
        $hasSnapshot = VehiclePlanSnapshotReadService::membershipsWithSnapshots($membershipIds, $tenantId);

        foreach ($items as &$item) {
            if ($hasSnapshot[$item['vehicle_plan_order_id']] ?? false) {
                $item['planned_qty'] = $item['vpoi_planned_qty'] ?? '0';
                $item['planned_weight_kg'] = $item['vpoi_planned_weight_kg'] ?? '0';
            } else {
                $item['planned_qty'] = $item['quantity'];
                $item['planned_weight_kg'] = $item['weight_kg'];
            }
        }
        unset($item);

        return $items;
    }

    // -----------------------------------------------------------------
    // Order Details -> Client Report
    // -----------------------------------------------------------------

    private function buildOrderDetails(Request $request): array
    {
        $filter = $this->resolveFilters($request);
        $plans = $this->planRows($filter);
        $this->guardPlanCount(count($plans));

        ['columns' => $columns, 'plans' => $report, 'items' => $items, 'invoices' => $invoices] = $this->clientReport($filter, $plans);

        return [
            'from' => $filter['from'],
            'to' => $filter['to'],
            'productColumns' => $columns,
            'notes' => self::CLIENT_REPORT_NOTES,
            'plans' => $report,
            'items' => array_map(fn (array $item): array => self::presentDetailItem($item, $invoices), $items),
        ];
    }


    // -----------------------------------------------------------------
    // P37 — single-vehicle summary
    // -----------------------------------------------------------------

    /** A file-name fragment: letters, digits, dot, dash and underscore only. */
    private static function safeFilePart(string $value): string
    {
        $clean = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $value), '-._');

        return $clean === '' ? 'vehicle' : substr($clean, 0, 40);
    }

    /**
     * order_id => list of {number,total} for issued invoices (company-scoped, one batched query, never joined into the
     * row queries so rows/quantities/amounts cannot multiply). credit notes are a separate table and never read here.
     *
     * @param list<string> $orderIds
     * @return array<string,list<array{number:string,total:string}>>
     */
    private static function invoiceDetails(array $orderIds, string $tenantId): array
    {
        $orderIds = array_values(array_unique($orderIds));
        if ($orderIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
        $out = [];
        foreach (Database::select(
            "SELECT order_id, invoice_number, total_amount FROM invoices
              WHERE tenant_id = ? AND order_id IN ($placeholders) ORDER BY invoice_number ASC",
            array_merge([$tenantId], $orderIds)
        ) as $inv) {
            $out[$inv['order_id']][$inv['invoice_number']] = ['number' => (string) $inv['invoice_number'], 'total' => (string) $inv['total_amount']];
        }

        return array_map('array_values', $out);
    }

    /**
     * The single-vehicle workbook. Sheet 1 "Vehicle Summary": company, vehicle, Plan/Trip Date period, then one block
     * per plan (plan number, date, status, that plan's own driver, one row per order with order no., invoice no.,
     * retailer, unit-wise planned quantity, weight and bill amount), a plan subtotal, and a vehicle total block. Sheet 2
     * "Order Details": the existing Client Report sheet for the same plans.
     *
     * Totals: quantities are summed per unit only (never across units) and are TRIP quantities — an order on two trips
     * counts once per trip. Money: "Bill amount" is the full order value on each trip row; the vehicle block states the
     * unique-order total and the unique-invoice total (each order/invoice once). Delivered/returned figures are not part
     * of this planning report and are not shown.
     *
     * @return array{spreadsheet: Spreadsheet, filename: string, planCount: int}
     */
    private function buildVehicleWorkbook(Request $request): array
    {
        $vehicleId = $request->query('vehicleId');
        if (!is_string($vehicleId) || $vehicleId === '') {
            throw HttpException::validation(['vehicleId' => ['Choose a vehicle to download its summary.']]);
        }
        $filter = $this->resolveFilters($request);
        $tenantId = Auth::tenantId();
        $vehicle = Database::selectOne(
            'SELECT id, code, registration_number, vehicle_type FROM vehicles WHERE id = :id AND tenant_id = :t',
            ['id' => $vehicleId, 't' => $tenantId]
        );
        if ($vehicle === null) {
            throw HttpException::notFound('Vehicle');
        }

        $plans = $this->planRows($filter);
        if (count($plans) > self::MAX_VEHICLE_PLANS) {
            throw HttpException::businessRule('to', sprintf('This vehicle has %s plans in the range; narrow the Plan/Trip Date range (limit %s).', number_format(count($plans)), number_format(self::MAX_VEHICLE_PLANS)));
        }
        $tenant = Database::selectOne('SELECT name, legal_name FROM tenants WHERE id = :id', ['id' => $tenantId]) ?? [];
        $company = trim((string) ($tenant['legal_name'] ?? '')) !== '' ? (string) $tenant['legal_name'] : (string) ($tenant['name'] ?? '');

        $items = $this->withPlannedItemValues($this->itemDetailRows($filter), $tenantId);
        $memberships = $this->clientMembershipRows($filter);
        $columns = self::clientProductColumns($items, $tenantId);
        $invoiceDetails = self::invoiceDetails(array_column($memberships, 'order_id'), $tenantId);
        $invoiceNumbers = array_map(static fn (array $l): array => array_column($l, 'number'), $invoiceDetails);
        $report = self::buildClientReport($plans, $memberships, $items, $columns, $invoiceNumbers);

        // Per membership: unit-wise planned quantity and planned weight. The membership identity comes from the plan rows
        // by (plan, order) because the report rows carry orderId only.
        $planIdByNumber = [];
        foreach ($plans as $plan) {
            $planIdByNumber[$plan['id']] = $plan;
        }
        $perMembership = [];
        foreach ($items as $item) {
            if (Money::isZero((string) $item['planned_qty'])) {
                continue;
            }
            $m = &$perMembership[$item['vehicle_plan_order_id']];
            $m['units'][$item['unit_code']] = Money::add($m['units'][$item['unit_code']] ?? '0', (string) $item['planned_qty']);
            $m['weight'] = Money::add($m['weight'] ?? '0', (string) $item['planned_weight_kg']);
            unset($m);
        }
        $membershipByPlanOrder = [];
        foreach ($memberships as $mem) {
            $membershipByPlanOrder[$mem['vehicle_plan_id'] . '|' . $mem['order_id']] = $mem['vehicle_plan_order_id'];
        }

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Vehicle Summary');
        $vehicleLabel = trim($vehicle['code'] . ' — ' . $vehicle['registration_number'] . ($vehicle['vehicle_type'] ? ' (' . $vehicle['vehicle_type'] . ')' : ''));
        $period = $filter['from'] === $filter['to'] ? $filter['from'] : $filter['from'] . ' to ' . $filter['to'];

        $sheet->setCellValue('A1', 'Vehicle Summary');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $meta = [
            ['Company', $company], ['Vehicle', $vehicleLabel], ['Plan/Trip Date', $period],
            ['Plans', (string) count($plans)],
        ];
        $r = 2;
        foreach ($meta as [$k, $v]) {
            $sheet->setCellValue("A{$r}", $k);
            $sheet->getStyle("A{$r}")->getFont()->setBold(true);
            $sheet->setCellValue("B{$r}", self::safeText($v));
            $r++;
        }
        $r++;

        $heads = ['Sr', 'Order No.', 'Invoice No.', 'Retailer', 'Salesman', 'Planned quantity (by unit)', 'Planned weight (KG)', 'Bill amount (full order value)', 'Invoice amount'];
        $fmtUnits = static function (array $units): string {
            ksort($units, SORT_STRING);
            $parts = [];
            foreach ($units as $u => $q) {
                $parts[] = Money::toFloat(Money::weight($q)) . ' ' . $u;
            }

            return $parts === [] ? '—' : implode('; ', $parts);
        };
        $vehicleUnits = [];
        $vehicleWeight = '0';
        $uniqueOrders = [];
        $uniqueInvoices = [];
        $tripOrders = 0;

        if ($plans === []) {
            $sheet->setCellValue("A{$r}", 'No vehicle plans found for this vehicle and Plan/Trip Date selection.');
            $sheet->getStyle("A{$r}")->getFont()->setItalic(true);
            $r += 2;
        }
        foreach ($report as $plan) {
            $planRow = $planIdByNumber[$plan['planId']];
            $sheet->setCellValue("A{$r}", self::safeText(sprintf('Plan %s — %s — %s', $plan['planNumber'], $plan['planDate'], $plan['status'])));
            $sheet->getStyle("A{$r}")->getFont()->setBold(true);
            $r++;
            $sheet->setCellValue("A{$r}", self::safeText(sprintf('Driver: %s (%s)   Starting godown: %s', $planRow['driver_name'], $planRow['driver_phone'], $planRow['dispatch_location_name'] ?? 'Not Set')));
            $r++;
            foreach ($heads as $i => $h) {
                $sheet->setCellValue([$i + 1, $r], $h);
            }
            $headRange = "A{$r}:I{$r}";
            $sheet->getStyle($headRange)->getFont()->setBold(true);
            $sheet->getStyle($headRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::HEADER_FILL);
            $sheet->getStyle($headRange)->getAlignment()->setWrapText(true);
            $r++;
            $planUnits = [];
            $planWeight = '0';
            $planBill = '0';
            $first = $r;
            foreach ($plan['rows'] as $row) {
                $memId = $membershipByPlanOrder[$plan['planId'] . '|' . $row['orderId']] ?? null;
                $m = $memId !== null ? ($perMembership[$memId] ?? ['units' => [], 'weight' => '0']) : ['units' => [], 'weight' => '0'];
                $invs = $invoiceDetails[$row['orderId']] ?? [];
                $invText = $invs === [] ? self::NO_INVOICE_TEXT : implode(', ', array_column($invs, 'number'));
                $invTotal = '0';
                foreach ($invs as $inv) {
                    $invTotal = Money::add($invTotal, $inv['total']);
                    $uniqueInvoices[$inv['number']] = $inv['total'];
                }
                $sheet->setCellValue([1, $r], $row['srNo']);
                $sheet->setCellValue([2, $r], self::safeText((string) $row['orderNumber']));
                $sheet->setCellValue([3, $r], self::safeText($invText . ($row['splitAcrossTrips'] ? ' †' : '')));
                $sheet->setCellValue([4, $r], self::safeText((string) $row['shopName']));
                $sheet->setCellValue([5, $r], self::safeText((string) ($row['salesman'] ?? '')));
                $sheet->setCellValue([6, $r], $fmtUnits($m['units']));
                $sheet->setCellValue([7, $r], Money::toFloat(Money::weight($m['weight'] ?? '0')));
                $sheet->setCellValue([8, $r], $row['billAmount']);
                if ($invs !== []) {
                    $sheet->setCellValue([9, $r], Money::toFloat(Money::money($invTotal)));
                } else {
                    $sheet->setCellValue([9, $r], self::NO_INVOICE_TEXT);
                }
                foreach ($m['units'] as $u => $q) {
                    $planUnits[$u] = Money::add($planUnits[$u] ?? '0', $q);
                    $vehicleUnits[$u] = Money::add($vehicleUnits[$u] ?? '0', $q);
                }
                $planWeight = Money::add($planWeight, $m['weight'] ?? '0');
                $vehicleWeight = Money::add($vehicleWeight, $m['weight'] ?? '0');
                $planBill = Money::add($planBill, (string) $row['billAmount']);
                $uniqueOrders[$row['orderId']] = (string) $row['billAmount'];
                $tripOrders++;
                $r++;
            }
            if ($plan['rows'] === []) {
                $sheet->setCellValue("A{$r}", 'No orders on this plan.');
                $sheet->getStyle("A{$r}")->getFont()->setItalic(true);
                $r++;
            }
            $sheet->setCellValue("A{$r}", self::safeText(sprintf('Plan subtotal — %s (%d order(s))', $plan['planNumber'], count($plan['rows']))));
            $sheet->setCellValue([6, $r], $fmtUnits($planUnits));
            $sheet->setCellValue([7, $r], Money::toFloat(Money::weight($planWeight)));
            $sheet->setCellValue([8, $r], Money::toFloat(Money::money($planBill)));
            $sheet->getStyle("A{$r}:I{$r}")->getFont()->setBold(true);
            $sheet->getStyle("A{$r}:I{$r}")->getBorders()->getTop()->setBorderStyle('thin');
            $sheet->getStyle("G{$first}:H{$r}")->getNumberFormat()->setFormatCode('#,##0.00');
            $r += 2;
        }

        $uniqueOrderTotal = array_reduce($uniqueOrders, static fn (string $c, string $v): string => Money::add($c, $v), '0');
        $uniqueInvoiceTotal = array_reduce($uniqueInvoices, static fn (string $c, string $v): string => Money::add($c, $v), '0');
        $sheet->setCellValue("A{$r}", 'Vehicle totals');
        $sheet->getStyle("A{$r}")->getFont()->setBold(true)->setSize(12);
        $r++;
        $totals = [
            ['Plans', (string) count($plans)],
            ['Order rows across trips (an order on two trips counts twice)', (string) $tripOrders],
            ['Unique orders', (string) count($uniqueOrders)],
            ['Trip quantity by unit (summed per unit only)', $fmtUnits($vehicleUnits)],
            ['Trip weight (KG)', (string) Money::toFloat(Money::weight($vehicleWeight))],
            ['Unique-order bill total (each order once)', number_format(Money::toFloat(Money::money($uniqueOrderTotal)), 2, '.', '')],
            ['Unique-invoice total (each issued invoice once; orders without an invoice excluded)', number_format(Money::toFloat(Money::money($uniqueInvoiceTotal)), 2, '.', '')],
        ];
        foreach ($totals as [$k, $v]) {
            $sheet->setCellValue("A{$r}", $k);
            $sheet->setCellValue("F{$r}", $v);
            $sheet->getStyle("A{$r}:F{$r}")->getFont()->setBold(true);
            $r++;
        }
        $r++;
        foreach ([
            'Quantities and weight are the planned (loaded) amounts for each trip, not delivered or returned amounts. Different units are never added together.',
            'Bill amount is the full order value and repeats on every trip an order is on; use the unique totals above for money. INVOICE NO. "Not generated" means no invoice exists yet (saving a plan never creates one); a re-planned order keeps its original invoice. † = order also on another trip.',
        ] as $note) {
            $sheet->setCellValue("A{$r}", 'Note: ' . $note);
            $sheet->getStyle("A{$r}")->getFont()->setItalic(true)->setSize(9);
            $r++;
        }
        foreach ([6, 16, 22, 34, 20, 34, 16, 20, 16] as $i => $w) {
            $sheet->getColumnDimensionByColumn($i + 1)->setWidth($w);
        }
        $sheet->getColumnDimensionByColumn(1)->setWidth(8);

        self::buildCombinedOrderDetailSheet($spreadsheet, $columns, $report, $filter['from'], $filter['to']);
        $spreadsheet->setActiveSheetIndex(0);

        $filename = 'vehicle-plan-summary_' . self::safeFilePart((string) $vehicle['registration_number'])
            . '_' . ($filter['from'] === $filter['to'] ? $filter['from'] : $filter['from'] . '_to_' . $filter['to']);
        if ($request->query('planId')) {
            $filename .= '_' . self::safeFilePart((string) ($plans[0]['plan_number'] ?? 'plan'));
        }

        return ['spreadsheet' => $spreadsheet, 'filename' => $filename . '.xlsx', 'planCount' => count($plans)];
    }

    /** @return array{spreadsheet: Spreadsheet, filename: string, planCount: int} */
    private function buildClientReportWorkbook(Request $request): array
    {
        $filter = $this->resolveFilters($request);
        $plans = $this->planRows($filter);

        if (count($plans) > self::MAX_CLIENT_REPORT_PLANS) {
            throw HttpException::businessRule(
                'to',
                sprintf(
                    'This range has %s vehicle plans; the Client Report export holds at most %s (one sheet per plan). Narrow the date range and try again.',
                    number_format(count($plans)),
                    number_format(self::MAX_CLIENT_REPORT_PLANS)
                )
            );
        }

        ['columns' => $columns, 'plans' => $report] = $this->clientReport($filter, $plans);

        $spreadsheet = new Spreadsheet();
        self::buildClientReportSheets($spreadsheet, $columns, $report);
        $spreadsheet->setActiveSheetIndex(0);

        $filename = $filter['from'] === $filter['to']
            ? sprintf('vehicle-plan-client-report_%s.xlsx', $filter['from'])
            : sprintf('vehicle-plan-client-report_%s_to_%s.xlsx', $filter['from'], $filter['to']);

        return ['spreadsheet' => $spreadsheet, 'filename' => $filename, 'planCount' => count($plans)];
    }

    /**
     * The whole Client Report read path shared by the JSON and XLSX outputs,
     * so screen, print and Excel always get the same columns in the same order.
     *
     * @return array{columns: list<array<string,string>>, plans: list<array<string,mixed>>, items: list<array<string,mixed>>, invoices: array<string,list<string>>}
     */
    private function clientReport(array $filter, array $plans): array
    {
        $tenantId = Auth::tenantId();
        $items = $this->withPlannedItemValues($this->itemDetailRows($filter), $tenantId);
        $memberships = $this->clientMembershipRows($filter);
        $columns = self::clientProductColumns($items, $tenantId);
        $invoices = self::clientInvoiceNumbers(array_column($memberships, 'order_id'), $tenantId);

        return [
            'columns' => $columns,
            'plans' => self::buildClientReport($plans, $memberships, $items, $columns, $invoices),
            'items' => $items,
            'invoices' => $invoices,
        ];
    }

    /**
     * One row per ACTIVE membership (= one order on one plan), carrying only
     * order-level facts. Every join here is to-one (order -> sales executive
     * -> user), never to items, invoices or payments, so orders.total_amount
     * can never be multiplied by the join.
     *
     * Rows come back in the report's own print sequence — order_number
     * ascending (SO/<FY>/<5-digit zero-padded>, so text order is document
     * order), then order_date and id as stable tie-breakers. This is a
     * read-time ORDER BY only; vehicle_plan_orders.sequence_no and the saved
     * stop sequence are never read or written here.
     *
     * `trip_count` counts the order's non-removed memberships across ALL
     * plans (not just the filtered range) — a scalar subquery, so it cannot
     * multiply rows — and marks an order split across trips.
     *
     * Every table is pinned to the plan's tenant as well as by its foreign
     * key (defence in depth; the filter already scopes vp.tenant_id).
     *
     * @return list<array<string,mixed>>
     */
    private function clientMembershipRows(array $filter): array
    {
        return Database::select(
            'SELECT vpo.id AS vehicle_plan_order_id, vpo.vehicle_plan_id,
                    vpo.retailer_name, vpo.route_name,
                    o.id AS order_id, o.order_number, o.total_amount,
                    su.name AS salesman_name,
                    (SELECT COUNT(*) FROM vehicle_plan_orders other
                      WHERE other.order_id = o.id AND other.tenant_id = vp.tenant_id AND other.removed_at IS NULL) AS trip_count
               FROM vehicle_plan_orders vpo
               JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id AND vp.tenant_id = vpo.tenant_id
               JOIN orders o ON o.id = vpo.order_id AND o.tenant_id = vp.tenant_id
               LEFT JOIN sales_executives se ON se.id = o.sales_executive_id AND se.tenant_id = vp.tenant_id
               LEFT JOIN users su ON su.id = se.user_id AND su.tenant_id = vp.tenant_id
              WHERE ' . implode(' AND ', $filter['where']) . ' AND vpo.removed_at IS NULL
              ORDER BY vp.plan_date ASC, vp.plan_number ASC, o.order_number ASC, o.order_date ASC, o.id ASC',
            $filter['params']
        );
    }

    /**
     * The report's product columns: one per distinct (product_id, unit_code)
     * that actually rides on the included trips — a line whose resolved
     * planned trip quantity is zero is not on the trip and adds no column.
     * Discovered from the report's own order lines, never from the catalog.
     *
     * Identity is the product id within this company, so two products with
     * similar names stay separate, and one product's differently-named order
     * lines (the name is snapshotted per order) share one column. A product
     * ordered in two units gets one column per unit — nothing is converted.
     *
     * Heading name: the product's current name in THIS company's catalog
     * (read-only lookup); an order-line name only if the catalog row is gone.
     * Order: the catalog's default display order (ProductController lists by
     * name), resolved in SQL so the collation matches the catalog screen,
     * then product id, then unit; products missing from the catalog follow.
     *
     * @param list<array<string,mixed>> $items withPlannedItemValues() rows
     * @return list<array{key:string,productId:string,name:string,unit:string}>
     */
    private static function clientProductColumns(array $items, string $tenantId): array
    {
        $units = [];
        $lineNames = [];
        foreach ($items as $item) {
            if (Money::isZero((string) $item['planned_qty'])) {
                continue;
            }
            $units[$item['product_id']][$item['unit_code']] = true;
            $lineNames[$item['product_id']] = (string) $item['product_name'];
        }
        if ($units === []) {
            return [];
        }

        $ids = array_keys($units);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $names = [];
        foreach (Database::select(
            "SELECT id, name FROM products WHERE tenant_id = ? AND id IN ($placeholders) ORDER BY name ASC, id ASC",
            array_merge([$tenantId], $ids)
        ) as $product) {
            $names[$product['id']] = (string) $product['name'];
        }

        $missing = array_diff_key($lineNames, $names);
        uksort($missing, static fn (string $a, string $b): int => strcmp($lineNames[$a], $lineNames[$b]) ?: strcmp($a, $b));
        $names += $missing;

        $columns = [];
        foreach ($names as $productId => $name) {
            $productUnits = array_keys($units[$productId]);
            sort($productUnits, SORT_STRING);
            foreach ($productUnits as $unit) {
                $columns[] = ['key' => $productId . '|' . $unit, 'productId' => $productId, 'name' => $name, 'unit' => $unit];
            }
        }

        return $columns;
    }

    /**
     * order_id => its issued invoice numbers, from the existing invoices
     * table, company-scoped. Invoices are raised once per order at dispatch
     * (OrderService::raiseInvoice(), UNIQUE(order_id)) and are never voided,
     * cancelled or superseded anywhere in this codebase, so every row is an
     * issued invoice. Queried separately and grouped here — never joined into
     * the row query — so even if an order ever had several invoices, rows,
     * quantities and amounts could not multiply; each distinct number is kept.
     *
     * @param list<string> $orderIds
     * @return array<string,list<string>>
     */
    private static function clientInvoiceNumbers(array $orderIds, string $tenantId): array
    {
        $orderIds = array_values(array_unique($orderIds));
        if ($orderIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
        $out = [];
        foreach (Database::select(
            "SELECT order_id, invoice_number FROM invoices
              WHERE tenant_id = ? AND order_id IN ($placeholders)
              ORDER BY invoice_number ASC",
            array_merge([$tenantId], $orderIds)
        ) as $invoice) {
            $out[$invoice['order_id']][$invoice['invoice_number']] = true;
        }

        return array_map('array_keys', $out);
    }

    /**
     * Pure assembly, no I/O. Trip quantities are the `planned_qty` values
     * withPlannedItemValues() already resolved (the shared membership-level
     * snapshot/legacy rule), so a split order shows only this trip's
     * allocation. Every on-trip line lands in its own product/unit column —
     * a line with no column is a programming error, never a silent drop.
     *
     * @param list<array<string,mixed>> $plans          planRows()
     * @param list<array<string,mixed>> $memberships    clientMembershipRows()
     * @param list<array<string,mixed>> $items          itemDetailRows() after withPlannedItemValues()
     * @param list<array{key:string,productId:string,name:string,unit:string}> $columns clientProductColumns()
     * @param array<string,list<string>> $invoices      clientInvoiceNumbers()
     * @return list<array<string,mixed>>
     */
    private static function buildClientReport(array $plans, array $memberships, array $items, array $columns, array $invoices): array
    {
        $keys = array_column($columns, 'key');
        $zero = array_fill_keys($keys, '0');

        $itemsByMembership = [];
        foreach ($items as $item) {
            $itemsByMembership[$item['vehicle_plan_order_id']][] = $item;
        }
        $membershipsByPlan = [];
        foreach ($memberships as $membership) {
            $membershipsByPlan[$membership['vehicle_plan_id']][] = $membership;
        }

        $out = [];
        foreach ($plans as $plan) {
            $rows = [];
            $totals = $zero;
            $planPresent = [];
            $billTotal = '0';
            $routeNames = [];

            foreach ($membershipsByPlan[$plan['id']] ?? [] as $membership) {
                $quantities = $zero;
                $present = [];
                $differsFromOrder = false;

                foreach ($itemsByMembership[$membership['vehicle_plan_order_id']] ?? [] as $item) {
                    $planned = (string) $item['planned_qty'];
                    if (Money::compare($planned, (string) $item['quantity']) !== 0) {
                        $differsFromOrder = true;
                    }
                    if (Money::isZero($planned)) {
                        continue;
                    }

                    $key = $item['product_id'] . '|' . $item['unit_code'];
                    if (!isset($quantities[$key])) {
                        throw new \LogicException("No Client Report column for product/unit $key.");
                    }
                    $quantities[$key] = Money::add($quantities[$key], $planned);
                    $present[$key] = $planPresent[$key] = true;
                }

                foreach ($quantities as $key => $qty) {
                    $totals[$key] = Money::add($totals[$key], $qty);
                }
                $billTotal = Money::add($billTotal, (string) $membership['total_amount']);

                $routeName = trim((string) ($membership['route_name'] ?? ''));
                if ($routeName !== '') {
                    $routeNames[$routeName] = true;
                }

                $rows[] = [
                    'srNo' => count($rows) + 1,
                    'orderId' => $membership['order_id'],
                    // Kept for identification (and Detailed Items cross-reference); never shown as INVOICE NO.
                    'orderNumber' => $membership['order_number'],
                    'invoiceNumbers' => $invoices[$membership['order_id']] ?? [],
                    'salesman' => $membership['salesman_name'],
                    'shopName' => $membership['retailer_name'],
                    // null = no quantity of this product/unit for this order on this trip (blank cell), never 0.
                    'quantities' => self::presentQuantities($quantities, $present),
                    'billAmount' => Money::toFloat(Money::money((string) $membership['total_amount'])),
                    // Reserved for handwritten entry at collection — never populated.
                    'cash' => null,
                    'online' => null,
                    'balance' => null,
                    'total' => null,
                    'remark' => null,
                    'tripQuantityDiffersFromOrder' => $differsFromOrder,
                    'splitAcrossTrips' => (int) $membership['trip_count'] > 1,
                ];
            }

            $routeNames = array_keys($routeNames);
            sort($routeNames, SORT_STRING | SORT_FLAG_CASE);

            $out[] = [
                'planId' => $plan['id'],
                'planNumber' => $plan['plan_number'],
                'planDate' => $plan['plan_date'],
                'status' => $plan['status'],
                'vehicleRegistrationNumber' => $plan['vehicle_registration_number'],
                'driverName' => $plan['driver_name'],
                'routeNames' => $routeNames,
                'rows' => $rows,
                'totals' => [
                    // Per product/unit column only; null where this trip carries none of it.
                    'quantities' => self::presentQuantities($totals, $planPresent),
                    'billAmount' => Money::toFloat(Money::money($billTotal)),
                ],
                'planNotes' => array_filter($rows, static fn (array $r): bool => $r['splitAcrossTrips']) !== []
                    ? [self::CLIENT_REPORT_SPLIT_NOTE]
                    : [],
            ];
        }

        return $out;
    }

    /**
     * @param array<string,string> $quantities
     * @param array<string,bool> $present
     * @return array<string,?float>
     */
    private static function presentQuantities(array $quantities, array $present): array
    {
        $out = [];
        foreach ($quantities as $key => $qty) {
            $out[$key] = isset($present[$key]) ? Money::toFloat(Money::weight($qty)) : null;
        }

        return $out;
    }

    /** Detailed Items on screen — the Order Details sheet's own columns, same values. */
    private static function presentDetailItem(array $item, array $invoices = []): array
    {
        $address = trim((string) ($item['delivery_address'] ?? ''));

        return [
            'planNumber' => $item['plan_number'],
            'planDate' => $item['plan_date'],
            'planStatus' => $item['plan_status'],
            'vehicleRegistrationNumber' => $item['vehicle_registration_number'],
            'driverName' => $item['driver_name'],
            'stopSequence' => $item['stop_sequence'] !== null ? (int) $item['stop_sequence'] : null,
            'retailerName' => $item['retailer_name'],
            'retailerCode' => $item['retailer_code'],
            'retailerPhone' => $item['retailer_phone'],
            'areaAddress' => $address !== '' ? $address : (string) ($item['area_name'] ?? ''),
            'orderNumber' => $item['order_number'],
            // P37 — the order's issued invoice number(s), from the one batched invoices lookup; [] = not generated.
            'invoiceNumbers' => $invoices[$item['order_id']] ?? [],
            'orderStatus' => $item['order_status'],
            'productName' => $item['product_name'],
            'sku' => $item['sku'],
            'unit' => $item['unit_code'],
            'orderedQuantity' => Money::toFloat((string) $item['quantity']),
            'itemWeightKg' => Money::toFloat((string) $item['weight_kg']),
            'orderTotalAmount' => Money::toFloat((string) $item['total_amount']),
            'plannedTripQuantity' => Money::toFloat((string) $item['planned_qty']),
            'plannedTripWeightKg' => Money::toFloat((string) $item['planned_weight_kg']),
        ];
    }

    // -----------------------------------------------------------------
    // Workbook assembly
    // -----------------------------------------------------------------

    /**
     * @param list<array<string,mixed>> $plans
     * @param array<string,array{totalQuantity:string,totalWeightKg:string,totalVolumeLtr:string}> $plannedTotals
     *        Vehicle Planning Phase 7E3C3 — VehiclePlanSnapshotReadService::totalsForPlans()'s
     *        own return shape, keyed by plan id; a plan absent here has zero
     *        active memberships (same convention $aggregates already uses).
     */
    private static function buildSummarySheet(
        Spreadsheet $spreadsheet, array $plans, array $aggregates, array $plannedTotals, array $stopCounts, string $from, string $to
    ): void {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Vehicle Plan Summary');

        $headers = [
            'Sr No', 'Vehicle Plan No', 'Plan Date', 'Status', 'Vehicle Number', 'Vehicle Type',
            'Driver Name', 'Driver Mobile', 'Starting Godown', 'Total Stops', 'Total Orders',
            'Total Ordered Quantity', 'Total Weight (KG)', 'Dispatched At', 'Completed At',
            // Vehicle Planning Phase 7E3C3 — additive only, appended after
            // every pre-existing column; nothing above this line changed.
            'Planned This Trip Quantity', 'Planned This Trip Weight (KG)',
        ];
        $lastCol = count($headers);

        $sheet->setCellValue('A1', 'Vehicle Plan Summary');
        $sheet->mergeCells([1, 1, $lastCol, 1]);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

        $sheet->setCellValue('A2', 'Date range: ' . $from . ' to ' . $to . '   |   Plans: ' . count($plans));
        $sheet->mergeCells([1, 2, $lastCol, 2]);
        $sheet->getStyle('A2')->getFont()->setItalic(true);

        $headerRow = 4;
        foreach ($headers as $i => $header) {
            $sheet->setCellValue([$i + 1, $headerRow], $header);
        }

        $headerRange = 'A' . $headerRow . ':' . Coordinate::stringFromColumnIndex($lastCol) . $headerRow;
        $sheet->getStyle($headerRange)->getFont()->setBold(true);
        $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::HEADER_FILL);
        $sheet->getRowDimension($headerRow)->setRowHeight(24);

        $rowIndex = $headerRow + 1;
        $sr = 1;
        foreach ($plans as $plan) {
            $agg = $aggregates[$plan['id']] ?? null;

            $sheet->setCellValue([1, $rowIndex], $sr++);
            $sheet->setCellValue([2, $rowIndex], self::safeText((string) $plan['plan_number']));
            $sheet->setCellValue([3, $rowIndex], (string) $plan['plan_date']);
            $sheet->setCellValue([4, $rowIndex], (string) $plan['status']);
            $sheet->setCellValue([5, $rowIndex], self::safeText((string) $plan['vehicle_registration_number']));
            $sheet->setCellValue([6, $rowIndex], self::safeText((string) ($plan['vehicle_type'] ?? '')));
            $sheet->setCellValue([7, $rowIndex], self::safeText((string) $plan['driver_name']));
            $sheet->setCellValue([8, $rowIndex], (string) $plan['driver_phone']);
            $sheet->setCellValue([9, $rowIndex], self::safeText((string) ($plan['dispatch_location_name'] ?? 'Not Set')));
            $sheet->setCellValue([10, $rowIndex], (int) ($stopCounts[$plan['id']] ?? 0));
            $sheet->setCellValue([11, $rowIndex], (int) ($agg['order_count'] ?? 0));
            $sheet->setCellValue([12, $rowIndex], Money::toFloat((string) ($agg['total_quantity'] ?? '0')));
            $sheet->setCellValue([13, $rowIndex], Money::toFloat((string) ($agg['total_weight_kg'] ?? '0')));
            $sheet->setCellValue([14, $rowIndex], self::toIst($plan['dispatched_at'] ?? null) ?? '');
            $sheet->setCellValue([15, $rowIndex], self::toIst($plan['completed_at'] ?? null) ?? '');

            // Vehicle Planning Phase 7E3C3 — additive planned-trip columns.
            // A plan absent from $plannedTotals has zero active memberships
            // (same nullable-aggregate convention $agg above already uses).
            $planned = $plannedTotals[$plan['id']] ?? ['totalQuantity' => '0', 'totalWeightKg' => '0', 'totalVolumeLtr' => '0'];
            $sheet->setCellValue([16, $rowIndex], Money::toFloat($planned['totalQuantity']));
            $sheet->setCellValue([17, $rowIndex], Money::toFloat($planned['totalWeightKg']));

            $rowIndex++;
        }

        $lastDataRow = $rowIndex - 1;
        if ($lastDataRow >= $headerRow + 1) {
            $sheet->getStyle('L' . ($headerRow + 1) . ':M' . $lastDataRow)->getNumberFormat()->setFormatCode('#,##0.000');
            // Vehicle Planning Phase 7E3C3 — new columns 16-17 (P:Q), same
            // number format as the existing quantity/weight columns above.
            $sheet->getStyle('P' . ($headerRow + 1) . ':Q' . $lastDataRow)->getNumberFormat()->setFormatCode('#,##0.000');
        }

        $widths = [
            8, 18, 14, 12, 16, 14, 20, 14, 20, 10, 10, 16, 16, 18, 18,
            // Vehicle Planning Phase 7E3C3 — new columns only; no existing width changed.
            20, 23,
        ];
        foreach ($widths as $i => $w) {
            $sheet->getColumnDimensionByColumn($i + 1)->setWidth($w);
        }

        $sheet->freezePane('A' . ($headerRow + 1));
        if ($lastDataRow >= $headerRow) {
            $sheet->setAutoFilter($headerRange);
        }
    }

    /**
     * The main export's "Order Details" sheet — intentionally changed
     * (2026-09-24) from one-row-per-order-item to ONE continuous,
     * date-wise table combining every matching order across every plan/trip
     * in the filtered range, in the client's own paper-report format. This
     * replaces the old per-item layout entirely (the on-screen "Detailed
     * Items" tab is a separate, unaffected JSON data path — see
     * buildOrderDetails()/presentDetailItem()).
     *
     * Row model: one row per order PER TRIP (matching buildClientReport()'s
     * own membership-level rows) — an order split across two trips gets two
     * separate, dated rows, each showing only that trip's own planned
     * quantities (the † marker + note explain this, unchanged wording from
     * the per-plan Client Report sheet). SR. NO. is numbered continuously
     * across the WHOLE export, never reset per plan. Product columns are
     * the report-wide union clientProductColumns() already computed (across
     * every plan in the filtered range, not per-plan) — recalculated fresh
     * on every request, never hard-coded.
     *
     * Two distinct totals rows, deliberately not one: TOTAL sums each
     * product/unit column in its own unit (never combined across
     * products) with BILL AMT. left blank to avoid it being misread as a
     * bill total; UNIQUE-ORDER BILL TOTAL is the only combined BILL AMT.
     * figure this sheet shows, and counts each distinct order exactly once
     * even though a split order occupies more than one row above (a plain
     * per-row sum would double-count it, since BILL AMT. is deliberately
     * the full order value on every one of its trip rows).
     *
     * @param list<array{key:string,productId:string,name:string,unit:string}> $columns clientProductColumns()
     * @param list<array<string,mixed>> $report buildClientReport() — plans, each with its own 'rows'
     */
    private static function buildCombinedOrderDetailSheet(
        Spreadsheet $spreadsheet, array $columns, array $report, string $from, string $to
    ): void {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Order Details');

        $firstProductCol = 7;                                       // A..F are SR NO..SHOP NAME
        $billCol = $firstProductCol + count($columns);
        $cashCol = $billCol + 1;
        $onlineCol = $billCol + 2;
        $lastCol = $billCol + 5;                                    // BALANCE, TOTAL, REMARK after ONLINE
        $last = Coordinate::stringFromColumnIndex($lastCol);
        $billLetter = Coordinate::stringFromColumnIndex($billCol);
        $firstProductLetter = Coordinate::stringFromColumnIndex($firstProductCol);

        // Flatten: plans already arrive date-wise, plan-number-wise (planRows()'s
        // own ORDER BY); each plan's own rows already arrive order-number-wise
        // (clientMembershipRows()'s own ORDER BY) — nothing is re-sorted here,
        // only re-numbered continuously instead of restarting per plan.
        $rows = [];
        $sr = 1;
        foreach ($report as $plan) {
            foreach ($plan['rows'] as $row) {
                // array_merge, not the `+` union operator: $row already
                // carries its OWN 'srNo' key (reset to 1 per plan by
                // buildClientReport()) — `+` would silently keep that first
                // occurrence instead of this sheet's own continuous counter.
                $rows[] = array_merge($row, ['planDate' => $plan['planDate'], 'planNumber' => $plan['planNumber'], 'srNo' => $sr++]);
            }
        }

        $sheet->setCellValue('A1', 'Vehicle Plan Order Details — Client Report');
        $sheet->mergeCells([1, 1, $lastCol, 1]);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

        $sheet->setCellValue('A2', sprintf('Date range: %s to %s   |   Orders: %d', $from, $to, count($rows)));
        $sheet->mergeCells([1, 2, $lastCol, 2]);
        $sheet->getStyle('A2')->getFont()->setItalic(true);

        if ($rows === []) {
            $sheet->setCellValue('A4', 'No matching orders for the selected filters.');
            $sheet->getStyle('A4')->getFont()->setItalic(true);

            return;
        }

        // Two-row heading, rows 4-5. Row 5 is the leaf row and carries EVERY
        // column's own label (unmerged), because it is the AutoFilter header
        // row: a label merged down from row 4 would leave row 5 empty and the
        // filter menus nameless. Row 4 holds only the RECEIVED group heading
        // over CASH/ONLINE; every other row-4 cell is left blank and drawn as
        // one tall heading cell with the label below it (see the borders
        // below), so the sheet still reads as a two-row grouped heading.
        $headings = ['SR. NO.', 'PLAN DATE', 'VEHICLE PLAN NO. / TRIP', 'SALESMAN', 'INVOICE NO.', 'SHOP NAME'];
        foreach ($columns as $column) {
            $headings[] = $column['name'] . "\n(" . $column['unit'] . ')';
        }
        $headings = [...$headings, 'BILL AMT.', 'CASH', 'ONLINE', 'BALANCE', 'TOTAL', 'REMARK'];
        foreach ($headings as $i => $heading) {
            $sheet->setCellValue([$i + 1, 5], self::safeText($heading));
        }
        $sheet->setCellValue([$cashCol, 4], 'RECEIVED');
        $sheet->mergeCells([$cashCol, 4, $onlineCol, 4]);
        $headRange = "A4:{$last}5";
        $sheet->getStyle($headRange)->getFont()->setBold(true);
        $sheet->getStyle($headRange)->getAlignment()->setHorizontal('center')->setVertical('center')->setWrapText(true);
        $sheet->getStyle($headRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::HEADER_FILL);

        $widths = self::combinedSheetWidths(count($columns));
        $sheet->getRowDimension(4)->setRowHeight(16);
        $sheet->getRowDimension(5)->setRowHeight(self::wrappedHeadingHeight($headings, $widths));

        $qtyFormat = static fn (float $q): string => floor($q) == $q ? '#,##0' : '#,##0.000';

        // Every column in $columns has at least one non-zero planned line
        // somewhere in the filtered range by construction
        // (clientProductColumns() only ever includes a column when that is
        // true) — so the TOTAL row below always has something to show for
        // every column, never a blank total for a column that IS shown.
        $globalTotals = array_fill_keys(array_column($columns, 'key'), '0');
        $uniqueOrderBill = []; // orderId => billAmount, first occurrence only — never overwritten, never summed twice.

        $r = 6;
        foreach ($rows as $row) {
            $invoiceText = $row['invoiceNumbers'] === [] ? self::NO_INVOICE_TEXT : implode(', ', $row['invoiceNumbers']);
            $sheet->setCellValue([1, $r], $row['srNo']);
            // A genuine Excel date (serial number), built from the DATE's own
            // y/m/d — plan_date is a business date, so no timezone is involved.
            [$y, $m, $d] = array_map('intval', explode('-', (string) $row['planDate']));
            $sheet->setCellValue([2, $r], ExcelDate::formattedPHPToExcel($y, $m, $d));
            $sheet->setCellValue([3, $r], self::safeText((string) $row['planNumber']));
            $sheet->setCellValue([4, $r], self::safeText((string) ($row['salesman'] ?? '')));
            $sheet->setCellValue([5, $r], self::safeText($invoiceText . ($row['splitAcrossTrips'] ? ' †' : '')));
            $sheet->setCellValue([6, $r], self::safeText((string) $row['shopName']));
            foreach ($columns as $i => $column) {
                $qty = $row['quantities'][$column['key']];
                if ($qty !== null) {
                    $sheet->setCellValue([$firstProductCol + $i, $r], $qty);
                    $sheet->getStyle([$firstProductCol + $i, $r])->getNumberFormat()->setFormatCode($qtyFormat($qty));
                    $globalTotals[$column['key']] = Money::add($globalTotals[$column['key']], Money::weight((string) $qty));
                }
            }
            $sheet->setCellValue([$billCol, $r], $row['billAmount']);

            // CASH/ONLINE/BALANCE/TOTAL/REMARK are never written here — left
            // genuinely blank, for handwritten entry at collection.

            if (!isset($uniqueOrderBill[$row['orderId']])) {
                $uniqueOrderBill[$row['orderId']] = (string) $row['billAmount'];
            }

            $r++;
        }
        $lastDataRow = $r - 1;

        // TOTAL: product/unit quantities only, each bold and in its own
        // unit, never combined with another product/unit. BILL AMT. is
        // deliberately left blank on THIS row — see UNIQUE-ORDER BILL TOTAL
        // directly below for the sheet's one combined bill figure.
        $sheet->setCellValue([1, $r], 'TOTAL');
        $sheet->mergeCells([1, $r, 6, $r]);
        foreach ($columns as $i => $column) {
            $total = Money::toFloat(Money::weight($globalTotals[$column['key']]));
            $sheet->setCellValue([$firstProductCol + $i, $r], $total);
            $sheet->getStyle([$firstProductCol + $i, $r])->getNumberFormat()->setFormatCode($qtyFormat($total));
        }
        $sheet->getStyle("A{$r}:{$last}{$r}")->getFont()->setBold(true);
        $totalRow = $r;
        $r++;

        // The sheet's ONE combined BILL AMT. figure, explicitly labelled so
        // it is never mistaken for a plain sum of the BILL AMT. column
        // above (which would double-count any split order — its BILL AMT.
        // is the full order value, shown on every one of its trip rows).
        $uniqueTotal = Money::toFloat(Money::money(array_reduce(
            $uniqueOrderBill, static fn (string $carry, string $v): string => Money::add($carry, $v), '0'
        )));
        $sheet->setCellValue([1, $r], 'UNIQUE-ORDER BILL TOTAL');
        $sheet->mergeCells([1, $r, $billCol - 1, $r]);
        $sheet->setCellValue([$billCol, $r], $uniqueTotal);
        $sheet->getStyle("A{$r}:{$last}{$r}")->getFont()->setBold(true);
        $uniqueRow = $r;

        $sheet->getStyle("A4:{$last}{$uniqueRow}")->getBorders()->getAllBorders()->setBorderStyle('thin');
        // Every heading except RECEIVED is one tall cell over rows 4-5: no
        // rule between its blank row-4 part and its row-5 label.
        for ($c = 1; $c <= $lastCol; $c++) {
            if ($c === $cashCol || $c === $onlineCol) {
                continue;
            }
            $sheet->getStyle([$c, 4])->getBorders()->getBottom()->setBorderStyle(Border::BORDER_NONE);
            $sheet->getStyle([$c, 5])->getBorders()->getTop()->setBorderStyle(Border::BORDER_NONE);
        }
        $sheet->getStyle("B6:B{$lastDataRow}")->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        $sheet->getStyle("B6:B{$lastDataRow}")->getAlignment()->setHorizontal('center');
        $sheet->getStyle("A6:{$last}{$lastDataRow}")->getAlignment()->setVertical('center');
        $sheet->getStyle('A6:A' . $lastDataRow)->getAlignment()->setHorizontal('center');
        $sheet->getStyle('F6:F' . $lastDataRow)->getAlignment()->setWrapText(true);
        $sheet->getStyle("{$firstProductLetter}6:{$last}{$lastDataRow}")->getAlignment()->setHorizontal('right');
        $sheet->getStyle("{$last}6:{$last}{$lastDataRow}")->getAlignment()->setHorizontal('left');
        $sheet->getStyle("{$billLetter}6:{$billLetter}{$lastDataRow}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle("{$billLetter}{$uniqueRow}")->getNumberFormat()->setFormatCode('#,##0.00');

        $r = $uniqueRow + 2;
        $notes = [
            ...self::CLIENT_REPORT_NOTES,
            'UNIQUE-ORDER BILL TOTAL counts each order once, even when it appears on more than one dated trip row below because it was split across trips (see the † marker).',
        ];
        foreach ($notes as $note) {
            $sheet->setCellValue("A{$r}", 'Note: ' . $note);
            $sheet->mergeCells("A{$r}:{$last}{$r}");
            $sheet->getStyle("A{$r}")->getFont()->setItalic(true)->setSize(9);
            $r++;
        }

        foreach ($widths as $i => $w) {
            $sheet->getColumnDimensionByColumn($i + 1)->setWidth($w);
        }

        // Identifying columns (SR NO..SHOP NAME) AND every header row frozen
        // together — freezePane(cell) freezes everything above and to the
        // left of it in one call.
        $sheet->freezePane($firstProductLetter . '6');
        // Leaf header row 5 plus every order row — never the TOTAL/UNIQUE-
        // ORDER BILL TOTAL rows or the notes, which must stay put when rows
        // are filtered.
        $sheet->setAutoFilter("A5:{$last}{$lastDataRow}");

        self::applyCombinedPrintLayout($sheet, $widths, $firstProductCol, $billCol);
    }

    /**
     * Column widths (Excel character units) for the combined Order Details
     * sheet, A..F then one per product column then BILL AMT., CASH, ONLINE,
     * BALANCE, TOTAL, REMARK. Sized to the content (dd/mm/yyyy dates,
     * VP/…/NNNNN, INV/…/NNNNN †, wrapped shop names and product headings,
     * quantities of a few digits) rather than generously, so more columns fit
     * a printed page at a readable scale.
     *
     * @return list<float>
     */
    private static function combinedSheetWidths(int $productCount): array
    {
        return [
            5, 11, 17, 13, 18, 22,
            ...array_fill(0, $productCount, 11),
            11, 9, 9, 9, 9, 13,
        ];
    }

    /**
     * Row height (points) that shows every wrapped heading in full. Excel does
     * not auto-fit a row whose height is set, and leaving it unset lets long
     * product names be clipped to one line, so it is estimated: characters per
     * line ≈ column width − 1, 13 pt per line at the sheet's 11 pt font.
     *
     * @param list<string> $headings
     * @param list<float> $widths
     */
    private static function wrappedHeadingHeight(array $headings, array $widths): float
    {
        $lines = 1;
        foreach ($headings as $i => $heading) {
            $perLine = max(1, (int) floor(($widths[$i] ?? 10) - 1));
            $n = 0;
            foreach (explode("\n", $heading) as $part) {
                $n += max(1, (int) ceil(mb_strlen($part) / $perLine));
            }
            $lines = max($lines, $n);
        }

        return min(8, $lines) * 13 + 4;
    }


    /**
     * Landscape A4, header rows 4-5 repeated on every page, and:
     *  - if the whole sheet fits one page wide at ≥ PRINT_MIN_FIT_SCALE %,
     *    fit it one page wide (the printing application picks the scale);
     *  - otherwise print at PRINT_SCALE % with SR. NO.–SHOP NAME (A:F)
     *    repeated on every page and explicit column breaks: each page takes
     *    as many whole product columns as fit, and BILL AMT. + the collection
     *    columns always stay together on the last page. Nothing is shrunk
     *    further and no column is ever dropped.
     *
     * Page widths are estimated from Excel column widths (≈ 7 px per
     * character + 5 px), the same conversion Excel uses for Calibri 11.
     *
     * @param list<float> $widths combinedSheetWidths()
     */
    private static function applyCombinedPrintLayout(Worksheet $sheet, array $widths, int $firstProductCol, int $billCol): void
    {
        $px = static fn (float $chars): int => (int) round($chars * 7 + 5);
        $colPx = array_map($px, $widths);
        $identPx = array_sum(array_slice($colPx, 0, $firstProductCol - 1));
        $trailingPx = array_sum(array_slice($colPx, $billCol - 1));

        $setup = $sheet->getPageSetup();
        $setup->setOrientation('landscape')->setPaperSize(9); // 9 = A4
        $setup->setRowsToRepeatAtTopByStartAndEnd(4, 5);
        $sheet->getPageMargins()->setLeft(0.3)->setRight(0.3)->setTop(0.4)->setBottom(0.4);

        if (array_sum($colPx) * self::PRINT_MIN_FIT_SCALE / 100 <= self::PRINT_PAGE_WIDTH_PX) {
            $setup->setFitToWidth(1)->setFitToHeight(0);

            return;
        }

        $setup->setScale(self::PRINT_SCALE);                    // also clears fit-to-page
        $setup->setColumnsToRepeatAtLeftByStartAndEnd('A', Coordinate::stringFromColumnIndex($firstProductCol - 1));

        $available = (int) floor(self::PRINT_PAGE_WIDTH_PX * 100 / self::PRINT_SCALE) - $identPx;
        $used = 0;
        for ($c = $firstProductCol; $c < $billCol; $c++) {
            $w = $colPx[$c - 1];
            if ($used > 0 && $used + $w > $available) {
                // A column break sits to the LEFT of the given cell's column.
                $sheet->setBreak(Coordinate::stringFromColumnIndex($c) . '1', Worksheet::BREAK_COLUMN);
                $used = 0;
            }
            $used += $w;
        }
        if ($used > 0 && $used + $trailingPx > $available) {
            $sheet->setBreak(Coordinate::stringFromColumnIndex($billCol) . '1', Worksheet::BREAK_COLUMN);
        }
    }

    /**
     * Client Report workbook: one sheet per plan, each a bordered dispatch/
     * collection sheet (date + route above, two-row heading with RECEIVED
     * grouped over CASH/ONLINE, one column per product/unit in the report's
     * shared order, bold totals row, notes). Prints A4 landscape with the
     * heading rows repeated; up to CLIENT_XLSX_FIT_PRODUCTS product columns
     * fit one page wide, beyond that pages split horizontally at 100% with
     * SR. NO.–SHOP NAME repeated on each.
     *
     * @param list<array{key:string,productId:string,name:string,unit:string}> $columns clientProductColumns()
     * @param list<array<string,mixed>> $report buildClientReport()
     */
    private static function buildClientReportSheets(Spreadsheet $spreadsheet, array $columns, array $report): void
    {
        $firstProductCol = 5;                                       // E
        $billCol = $firstProductCol + count($columns);
        $cashCol = $billCol + 1;
        $onlineCol = $billCol + 2;
        $lastCol = $billCol + 5;                                    // BALANCE, TOTAL, REMARK after ONLINE
        $last = Coordinate::stringFromColumnIndex($lastCol);
        $billLetter = Coordinate::stringFromColumnIndex($billCol);
        $firstProductLetter = Coordinate::stringFromColumnIndex($firstProductCol);

        if ($report === []) {
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Client Report');
            $sheet->setCellValue('A1', 'No vehicle plans found for the selected date range.');

            return;
        }

        $qtyFormat = static fn (float $q): string => floor($q) == $q ? '#,##0' : '#,##0.000';

        $usedTitles = [];
        foreach ($report as $index => $plan) {
            $sheet = $index === 0 ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();

            // Sheet titles forbid / \ ? * [ ] : and are capped at 31 characters.
            $title = substr((string) preg_replace('~[\\\\/?*\[\]:]~', '-', (string) $plan['planNumber']), 0, 28);
            $unique = $title;
            for ($n = 2; isset($usedTitles[$unique]); $n++) {
                $unique = $title . '~' . $n;
            }
            $usedTitles[$unique] = true;
            $sheet->setTitle($unique);

            $routes = $plan['routeNames'] === [] ? '—' : implode(', ', $plan['routeNames']);
            $sheet->setCellValue('A1', self::safeText('DATE: ' . date('d/m/Y', strtotime((string) $plan['planDate'])) . '      ROUTE / BEAT: ' . $routes));
            $sheet->mergeCells("A1:{$last}1");
            $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
            $sheet->setCellValue('A2', self::safeText(sprintf(
                'Vehicle Plan: %s   |   Vehicle: %s   |   Driver: %s',
                $plan['planNumber'], $plan['vehicleRegistrationNumber'], $plan['driverName']
            )));
            $sheet->mergeCells("A2:{$last}2");

            // Two-row heading: every column spans rows 4-5 except CASH/ONLINE,
            // which sit under a RECEIVED group heading.
            $headings = ['SR. NO.', 'SALESMAN', 'INVOICE NO.', 'SHOP NAME'];
            foreach ($columns as $column) {
                $headings[] = $column['name'] . "\n(" . $column['unit'] . ')';
            }
            $headings[] = 'BILL AMT.';
            foreach ($headings as $i => $heading) {
                $sheet->setCellValue([$i + 1, 4], self::safeText($heading));
                $sheet->mergeCells([$i + 1, 4, $i + 1, 5]);
            }
            $sheet->setCellValue([$cashCol, 4], 'RECEIVED');
            $sheet->mergeCells([$cashCol, 4, $onlineCol, 4]);
            $sheet->setCellValue([$cashCol, 5], 'CASH');
            $sheet->setCellValue([$onlineCol, 5], 'ONLINE');
            foreach (['BALANCE', 'TOTAL', 'REMARK'] as $i => $heading) {
                $sheet->setCellValue([$onlineCol + 1 + $i, 4], $heading);
                $sheet->mergeCells([$onlineCol + 1 + $i, 4, $onlineCol + 1 + $i, 5]);
            }
            $headRange = "A4:{$last}5";
            $sheet->getStyle($headRange)->getFont()->setBold(true);
            $sheet->getStyle($headRange)->getAlignment()->setHorizontal('center')->setVertical('center')->setWrapText(true);
            $sheet->getStyle($headRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::HEADER_FILL);
            $sheet->getRowDimension(4)->setRowHeight(34);
            $sheet->getRowDimension(5)->setRowHeight(22);

            $r = 6;
            foreach ($plan['rows'] as $row) {
                $invoiceText = $row['invoiceNumbers'] === [] ? self::NO_INVOICE_TEXT : implode(', ', $row['invoiceNumbers']);
                $sheet->setCellValue([1, $r], $row['srNo']);
                $sheet->setCellValue([2, $r], self::safeText((string) ($row['salesman'] ?? '')));
                $sheet->setCellValue([3, $r], self::safeText($invoiceText . ($row['splitAcrossTrips'] ? ' †' : '')));
                $sheet->setCellValue([4, $r], self::safeText((string) $row['shopName']));
                foreach ($columns as $i => $column) {
                    $qty = $row['quantities'][$column['key']];
                    if ($qty !== null) {
                        $sheet->setCellValue([$firstProductCol + $i, $r], $qty);
                        $sheet->getStyle([$firstProductCol + $i, $r])->getNumberFormat()->setFormatCode($qtyFormat($qty));
                    }
                }
                $sheet->setCellValue([$billCol, $r], $row['billAmount']);
                $r++;
            }

            // Totals: each product/unit column in its own unit, and BILL AMT.
            // The collection columns are never totalled.
            $sheet->setCellValue([1, $r], 'TOTAL');
            $sheet->mergeCells([1, $r, 4, $r]);
            foreach ($columns as $i => $column) {
                $qty = $plan['totals']['quantities'][$column['key']];
                if ($qty !== null) {
                    $sheet->setCellValue([$firstProductCol + $i, $r], $qty);
                    $sheet->getStyle([$firstProductCol + $i, $r])->getNumberFormat()->setFormatCode($qtyFormat($qty));
                }
            }
            $sheet->setCellValue([$billCol, $r], $plan['totals']['billAmount']);
            $sheet->getStyle("A{$r}:{$last}{$r}")->getFont()->setBold(true);
            $sheet->getStyle("A{$r}")->getAlignment()->setHorizontal('right');
            $totalRow = $r;

            $sheet->getStyle("A4:{$last}{$totalRow}")->getBorders()->getAllBorders()->setBorderStyle('thin');
            $sheet->getStyle("A4:{$last}{$totalRow}")->getAlignment()->setVertical('center');
            $sheet->getStyle('A6:A' . $totalRow)->getAlignment()->setHorizontal('center');
            $sheet->getStyle('D6:D' . $totalRow)->getAlignment()->setWrapText(true);
            $sheet->getStyle("{$firstProductLetter}6:{$last}{$totalRow}")->getAlignment()->setHorizontal('right');
            $sheet->getStyle("{$last}6:{$last}{$totalRow}")->getAlignment()->setHorizontal('left');
            $sheet->getStyle("{$billLetter}6:{$billLetter}{$totalRow}")->getNumberFormat()->setFormatCode('#,##0.00');

            $r = $totalRow + 2;
            foreach ([...self::CLIENT_REPORT_NOTES, ...$plan['planNotes']] as $note) {
                $sheet->setCellValue("A{$r}", 'Note: ' . $note);
                $sheet->mergeCells("A{$r}:{$last}{$r}");
                $sheet->getStyle("A{$r}")->getFont()->setItalic(true)->setSize(9);
                $r++;
            }

            foreach ([6, 16, 20, 38] as $i => $w) {
                $sheet->getColumnDimensionByColumn($i + 1)->setWidth($w);
            }
            foreach (array_keys($columns) as $i) {
                $sheet->getColumnDimensionByColumn($firstProductCol + $i)->setWidth(14);
            }
            foreach ([13, 11, 11, 11, 11, 18] as $i => $w) {
                $sheet->getColumnDimensionByColumn($billCol + $i)->setWidth($w);
            }

            $setup = $sheet->getPageSetup();
            $setup->setOrientation('landscape')->setPaperSize(9); // 9 = A4
            $setup->setRowsToRepeatAtTopByStartAndEnd(4, 5);
            if (count($columns) <= self::CLIENT_XLSX_FIT_PRODUCTS) {
                $setup->setFitToWidth(1)->setFitToHeight(0);
            } else {
                $setup->setFitToPage(false)->setScale(100);
                $setup->setColumnsToRepeatAtLeftByStartAndEnd('A', 'D');
            }
            $sheet->getPageMargins()->setLeft(0.3)->setRight(0.3)->setTop(0.4)->setBottom(0.4);
            $sheet->freezePane('E6');
        }
    }

    /**
     * Neutralise spreadsheet formula injection on free-text fields — a
     * retailer/product/driver name beginning =, +, - or @ would otherwise
     * execute when the workbook is opened. Same rule as
     * ReportController::csvSafe(), applied here too since Xlsx cells are
     * exactly as susceptible as CSV cells to this.
     */
    private static function safeText(string $value): string
    {
        if ($value === '' || is_numeric($value)) {
            return $value;
        }

        return preg_match('/^[=+\-@]/', $value) === 1 ? "'" . $value : $value;
    }

    /** UTC storage -> business-timezone display, for the two DATETIME columns this report ever renders. */
    private static function toIst(?string $utc): ?string
    {
        if ($utc === null || $utc === '') {
            return null;
        }

        try {
            $dt = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));

            return $dt->setTimezone(new \DateTimeZone(Clock::BUSINESS_TZ))->format('Y-m-d H:i:s');
        } catch (\Exception) {
            return $utc;
        }
    }
}
