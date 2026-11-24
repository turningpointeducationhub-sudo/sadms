<?php declare(strict_types=1);

namespace App\Http\Controllers;

// Scoped exactly like VehiclePlanSummaryController's own require — only the export pays for phpspreadsheet.
require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Domain\TripStockReconciliationService;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * P28a — GET /vehicle-plans/{id}/stock-reconciliation and its Excel report. SUPER_ADMIN only (route table + this
 * explicit second gate, same as every other vehicle-plan/reconciliation controller). Read-only: no write, no audit.
 *
 * The report is separate from the Vehicle Plan Summary, which stays the planning/loading document unchanged.
 */
final class TripStockReconciliationController
{
    private const HEADER_FILL = 'E7EEF6';

    public function show(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        Response::json(TripStockReconciliationService::forPlan($params['id']));
    }

    /**
     * P28b — POST /vehicle-plans/{id}/stock-reconciliation/receipts: one Verify & Approve of physically received goods
     * (saleable -> stock once; damaged -> held, no stock). Same core, limits and retry protection as the order-level
     * Receive Rejected Return. Responds with the refreshed trip read model.
     */
    public function receipt(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $result = \App\Domain\DeliveryReturnService::receiveTripReceipt($params['id'], $request->all());

        Response::json(['receipt' => $result] + TripStockReconciliationService::forPlan($params['id']));
    }

    /**
     * P28c — trip-reconciliation actions after receipt. Each responds with its result and the refreshed trip read model.
     * Rules, locks, retry protection and pause handling: TripReconciliationActionsService.
     */
    public function declareShortage(Request $request, array $params): never { $this->act($params, fn () => \App\Domain\TripReconciliationActionsService::declareShortage($params['id'], $request->all())); }
    public function withdrawShortage(Request $request, array $params): never { $this->act($params, fn () => \App\Domain\TripReconciliationActionsService::withdrawShortage($params['id'], $params['shortageId'], $request->all())); }
    public function approveLoss(Request $request, array $params): never { $this->act($params, fn () => \App\Domain\TripReconciliationActionsService::approveLoss($params['id'], $request->all())); }
    public function damagedDecision(Request $request, array $params): never { $this->act($params, fn () => \App\Domain\TripReconciliationActionsService::decideDamaged($params['id'], $request->all())); }
    public function recovery(Request $request, array $params): never { $this->act($params, fn () => \App\Domain\TripReconciliationActionsService::recoverLoss($params['id'], $request->all())); }
    public function correction(Request $request, array $params): never { $this->act($params, fn () => \App\Domain\TripReconciliationActionsService::correct($params['id'], $request->all())); }
    public function signOff(Request $request, array $params): never { $this->act($params, fn () => \App\Domain\TripReconciliationActionsService::signOff($params['id'], $request->all())); }
    public function reopen(Request $request, array $params): never { $this->act($params, fn () => \App\Domain\TripReconciliationActionsService::reopen($params['id'], $request->all())); }

    private function act(array $params, callable $action): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $result = $action();

        Response::json(['result' => $result] + TripStockReconciliationService::forPlan($params['id']));
    }

    public function export(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $data = TripStockReconciliationService::forPlan($params['id']);
        $book = self::workbook($data);
        $filename = 'trip-stock-reconciliation_' . preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $data['plan']['planNumber']) . '.xlsx';

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0');
        (new Xlsx($book))->save('php://output');
        exit;
    }

    /** @param array<string,mixed> $data forPlan() output */
    public static function workbook(array $data): Spreadsheet
    {
        $book = new Spreadsheet();
        $plan = $data['plan'];

        // ---- Sheet 1: trip + product summary (per product AND unit; never a total across units)
        $s = $book->getActiveSheet();
        $s->setTitle('Product Summary');
        self::title($s, $data);
        $cols = ['Product', 'SKU', 'Unit', 'Planned', 'Delivered', 'Not Accepted (attempts)', 'Expected Back — Not Attempted (recorded)',
            'Restocked', 'Damaged: awaiting decision', 'Damaged: disposed', 'Damaged: back to stock after inspection', 'Lost (approved)',
            'Recovered after loss', 'Net lost', 'Missing — under investigation', 'Awaiting Return', 'Resolved (legacy, no detail)',
            'Not Attempted (no return record)', 'Cancelled Order Qty', 'Planned Weight (KG, order snapshot)', 'Orders'];
        self::header($s, 6, $cols);
        $row = 7;
        foreach ($data['products'] as $p) {
            $vals = [$p['productName'], $p['sku'], $p['unit'], $p['plannedQty'], $p['deliveredQty'], $p['notAcceptedQty'],
                $p['expectedNotAttemptedQty'], $p['restockedQty'], $p['damagedUndecidedQty'], $p['damagedDisposedQty'], $p['damagedRestockedQty'],
                $p['lostQty'], $p['recoveredSaleableQty'] + $p['recoveredDamagedQty'], $p['netLostQty'], $p['missingQty'], $p['awaitingReturnQty'],
                $p['legacyResolvedQty'], $p['notAttemptedQty'], $p['cancelledOrderQty'], $p['plannedWeightKg'], $p['orderCount']];
            self::put($s, $row, $vals);
            self::formatQtyCells($s, $row, 'D', 'S', (int) $p['unitDecimals']);
            $s->getStyle("T$row")->getNumberFormat()->setFormatCode('#,##0.000');
            $row++;
        }
        $row++;
        foreach ([
            'Quantities are in each product\'s own unit; KG, BAG and PCS are never added together, so there is no total row.',
            $data['loading']['excelNote'] ?? '"Planned" is the trip plan. Physical loading is not recorded in this version, so no quantity here is a confirmed load.',
            '"Expected back — not attempted (recorded)": recorded when the trip was completed; receivable like not-accepted goods.',
            '"Not attempted (no return record)": a calculation for trips still out or completed before trip stock reconciliation; not receivable.',
            '"Damaged": physically received, not saleable; it enters saleable stock only when returned after inspection; disposal moves no stock.',
            '"Missing — under investigation": declared shortage, not written off. "Lost (approved)": approved loss of declared missing goods (quantities only, no money).',
            '"Recovered after loss" / "Net lost": goods found after an approved loss, recorded separately; the original loss stays as recorded.',
            '"Resolved": return quantities are accounted for — every not-accepted or never-attempted quantity has a record (restocked, damaged (held) or written off). Damaged (held) goods may still await a separate decision. This is not a reconciliation sign-off.',
            '"Cancelled order qty": the order was cancelled after dispatch and its quantity was credited back to stock by the cancellation, without a physical receipt.',
        ] as $note) {
            $s->setCellValue("A$row", 'Note: ' . $note);
            $row++;
        }

        // ---- Sheet 2: order lines
        $s = $book->createSheet();
        $s->setTitle('Order Lines');
        self::title($s, $data);
        self::header($s, 6, ['Stop', 'Order', 'Order Status', 'Shop', 'Product', 'Unit', 'Planned', 'Planned From', 'Delivered',
            'Not Accepted', 'Expected Back (not attempted)', 'Restocked', 'Damaged: awaiting decision', 'Damaged: disposed', 'Damaged: back to stock',
            'Lost (approved)', 'Recovered after loss', 'Net lost', 'Missing', 'Awaiting Return', 'Resolved (legacy)', 'Not Attempted (no record)', 'State']);
        $row = 7;
        foreach ($data['orders'] as $o) {
            foreach ($o['lines'] as $l) {
                self::put($s, $row, [$o['stopSequence'], $o['orderNumber'], $o['orderStatus'], $o['retailerName'], $l['productName'], $l['unit'],
                    $l['plannedQty'], $l['plannedSource'] === 'TRIP_SNAPSHOT' ? 'Trip snapshot' : 'Order quantity (older plan)',
                    $l['deliveredQty'], $l['notAcceptedQty'], $l['expectedNotAttemptedQty'], $l['restockedQty'], $l['damagedUndecidedQty'],
                    $l['damagedDisposedQty'], $l['damagedRestockedQty'], $l['lostQty'], $l['recoveredSaleableQty'] + $l['recoveredDamagedQty'], $l['netLostQty'],
                    $l['missingQty'], $l['awaitingReturnQty'], $l['legacyResolvedQty'], $l['notAttemptedQty'], self::stateLabel($l['state'])]);
                self::formatQtyCells($s, $row, 'G', 'G', (int) $l['unitDecimals']);
                self::formatQtyCells($s, $row, 'I', 'V', (int) $l['unitDecimals']);
                $row++;
            }
        }

        // ---- Sheet 3: attempts
        $s = $book->createSheet();
        $s->setTitle('Delivery Attempts');
        self::title($s, $data);
        self::header($s, 6, ['When (IST)', 'Order', 'Shop', 'Attempt', 'Reason', 'Driver', 'Product', 'Unit', 'Delivered', 'Not Accepted', 'Pending Return', 'Notes']);
        $row = 7;
        foreach ($data['orders'] as $o) {
            foreach ($o['attempts'] as $a) {
                $label = $a['outcome'] !== null ? ucfirst(strtolower((string) $a['outcome'])) . ' delivery' : ucfirst(strtolower((string) $a['eventType']));
                $lines = $a['lines'] !== [] ? $a['lines'] : [['productName' => '(no product lines recorded)', 'unit' => null, 'deliveredQty' => null, 'notAcceptedQty' => null, 'pendingReturnQty' => null]];
                foreach ($lines as $l) {
                    self::put($s, $row, [self::ist($a['occurredAt']), $o['orderNumber'], $o['retailerName'], $label, $a['reason'], $a['driverName'],
                        $l['productName'], $l['unit'], $l['deliveredQty'], $l['notAcceptedQty'], $l['pendingReturnQty'], $a['notes']]);
                    $row++;
                }
            }
        }

        // ---- Sheet 4: physical returns (history; reversed rows kept)
        $s = $book->createSheet();
        $s->setTitle('Returns');
        self::title($s, $data);
        self::header($s, 6, ['When (IST)', 'Order', 'Product', 'Unit', 'Quantity', 'Disposition', 'Source', 'Receiving Godown', 'Reason', 'Recorded By', 'Reversed', 'Whole-unit Note']);
        $row = 7;
        foreach ($data['returns'] as $r) {
            self::put($s, $row, [self::ist($r['createdAt']), $r['orderNumber'], $r['productName'], $r['unit'], $r['returnedQty'],
                $r['disposition'] === 'RESTOCK' ? 'Restocked' : ($r['disposition'] === 'DAMAGED_RECEIVED' ? 'Damaged — held'
                    : ($r['historicalWriteOff'] ? 'Written off before P28c (no shortage declaration)' : 'Lost (approved)')),
                $r['tripReturnExpectationId'] !== null ? 'Never attempted' : 'Not accepted at attempt', $r['receivingGodownName'] ?? '—',
                $r['reason'], $r['receivedByUserName'],
                $r['reversedAt'] !== null ? self::ist($r['reversedAt']) : '',
                $r['breaksWholeUnitRule'] ? 'Recorded before the whole-unit check; shown as recorded' : '']);
            $s->getStyle("E$row")->getNumberFormat()->setFormatCode('#,##0.###');
            $row++;
        }

        // ---- Sheet 5 (P28c): history — shortages, withdrawals, approved losses, recoveries, damaged decisions, corrections, sign-off
        $s = $book->createSheet();
        $s->setTitle('History');
        self::title($s, $data);
        self::header($s, 6, ['When (IST)', 'Action', 'Order', 'Quantity', 'Details', 'Reason', 'By', 'Corrected']);
        $row = 7;
        $orderNo = [];
        foreach ($data['orders'] as $o) { $orderNo[$o['orderId']] = $o['orderNumber']; }
        $events = [];
        foreach ($data['shortages'] as $sh) {
            $events[] = [$sh['declaredAt'], 'Shortage declared', $orderNo[$sh['orderId']] ?? '', $sh['declaredQty'],
                'Driver\'s explanation (told to admin by the driver): ' . $sh['driverExplanation'], $sh['adminReason'], $sh['declaredByName'], ''];
            foreach ($sh['withdrawals'] as $w) {
                $events[] = [$w['createdAt'], 'Shortage withdrawn', $orderNo[$sh['orderId']] ?? '', (float) $w['qty'], '', $w['reason'], $w['actorName'], ''];
            }
        }
        foreach ($data['returns'] as $r) {
            if ($r['disposition'] === 'WRITTEN_OFF' && !$r['historicalWriteOff']) {
                $events[] = [$r['createdAt'], 'Loss approved', $r['orderNumber'], $r['returnedQty'], 'Quantities only — no stock or money change', $r['reason'],
                    $r['receivedByUserName'], $r['reversedAt'] !== null ? self::ist($r['reversedAt']) . ' — ' . $r['reversalReason'] : ''];
            }
        }
        foreach ($data['recoveries'] as $r) {
            $events[] = [$r['createdAt'], 'Recovered after loss', $orderNo[$r['orderId']] ?? '', $r['saleableQty'] + $r['damagedQty'],
                'saleable ' . $r['saleableQty'] . ', damaged ' . $r['damagedQty'] . ($r['afterRedispatch'] ? ' — after replacement dispatch' : ''), $r['reason'], $r['actorName'],
                $r['reversedAt'] !== null ? self::ist($r['reversedAt']) . ' — ' . $r['reversalReason'] : ''];
        }
        foreach ($data['decisions'] as $d) {
            $events[] = [$d['createdAt'], $d['decision'] === 'DISPOSED' ? 'Damaged — disposed' : 'Damaged — back to stock after inspection', $orderNo[$d['orderId']] ?? '',
                $d['qty'], (string) $d['inspectionNote'], $d['reason'], $d['actorName'], $d['reversedAt'] !== null ? self::ist($d['reversedAt']) . ' — ' . $d['reversalReason'] : ''];
        }
        foreach ($data['corrections'] as $c) {
            $events[] = [$c['createdAt'], 'Correction', $orderNo[$c['orderId']] ?? '', (float) $c['stockReducedQty'], 'Entry ' . $c['entryType'], $c['reason'], $c['actorName'], ''];
        }
        foreach ($data['reconciliation']['history'] as $h) {
            $events[] = [$h['createdAt'], $h['action'] === 'SIGN_OFF' ? 'Signed off — physical stock only, not a financial settlement' : 'Reopened', '', null, '', (string) $h['note'], $h['actorName'], ''];
        }
        usort($events, static fn (array $a, array $b): int => strcmp((string) $a[0], (string) $b[0]));
        foreach ($events as $e) {
            $e[0] = self::ist($e[0]);
            self::put($s, $row, $e);
            $s->getStyle("D$row")->getNumberFormat()->setFormatCode('#,##0.###');
            $row++;
        }

        // Column widths from the table only: the header row (6) and the rows below it up to the first empty row.
        // Auto-size also measured the title lines (A1–A4) and the "Note:" lines under the Product Summary table, so
        // column A became as wide as the longest sentence on every sheet; those lines still show in full, flowing into
        // the empty cells beside them. Formatting only — no value, unit or number format changes.
        foreach ($book->getAllSheets() as $sheet) {
            $maxRow = 6;
            while ($maxRow < $sheet->getHighestRow() && (string) $sheet->getCell('A' . ($maxRow + 1))->getValue() !== '') {
                $maxRow++;
            }
            foreach (range(1, 23) as $i) {
                $col = Coordinate::stringFromColumnIndex($i);
                $len = 0;
                for ($r = 6; $r <= $maxRow; $r++) {
                    $len = max($len, mb_strlen((string) $sheet->getCell($col . $r)->getFormattedValue()));
                }
                $sheet->getColumnDimension($col)->setWidth($len === 0 ? 10 : min(max($len + 2, 8), 60));
            }
            $sheet->freezePane('A7');
        }
        $book->setActiveSheetIndex(0);

        return $book;
    }

    public static function stateLabel(string $state): string
    {
        return match ($state) {
            TripStockReconciliationService::LINE_DELIVERED => 'Delivered',
            // P28c (O8): the same words as the screen and print.
            TripStockReconciliationService::LINE_ACCOUNTED => 'Resolved',
            TripStockReconciliationService::LINE_AWAITING_RETURN => 'Awaiting return',
            TripStockReconciliationService::LINE_MISSING => 'Missing — under investigation',
            TripStockReconciliationService::LINE_DAMAGED_UNDECIDED => 'Damaged — awaiting decision',
            TripStockReconciliationService::LINE_NOT_ATTEMPTED => 'Not attempted',
            TripStockReconciliationService::LINE_ON_VEHICLE => 'Trip in progress',
            TripStockReconciliationService::LINE_CANCELLED => 'Order cancelled',
            TripStockReconciliationService::LINE_INCONSISTENT => 'Inconsistent',
            default => $state,
        };
    }

    private static function title(Worksheet $s, array $data): void
    {
        $p = $data['plan'];
        $s->setCellValue('A1', 'Trip Stock Reconciliation — ' . $p['planNumber'] . ' (' . $p['planDate'] . ')');
        $s->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $s->setCellValue('A2', 'Vehicle ' . $p['vehicleRegistrationNumber'] . ' · Driver ' . $p['driverName'] . ' · Godown '
            . ($p['godownName'] ?? '—') . ($p['godownCode'] ? ' (' . $p['godownCode'] . ')' : ''));
        $s->setCellValue('A3', 'Trip status ' . $p['status'] . ($p['completedAt'] ? ' · completed ' . self::ist($p['completedAt']) . ' IST' : '')
            . ' · ' . self::tripStateLabel($data) . ' · ' . $data['loading']['label']);
        $s->setCellValue('A4', 'Read-only report. Generated ' . self::ist(gmdate('Y-m-d H:i:s')) . ' IST. Not a loading document — see Vehicle Plan Summary for that.');
    }

    /** Trip status in the screen's words; "return quantities resolved" is never a sign-off. */
    public static function tripStateLabel(array $data): string
    {
        $r = $data['reconciliation'] ?? [];
        if (($r['signedOff'] ?? false) === true) {
            return 'Physical stock reconciled — signed off ' . self::ist($r['signedOffAt']) . ' IST by ' . $r['signedOffByName'] . ' (physical stock only, not a financial settlement)';
        }
        $label = match ($data['tripState']) {
            'NOT_DISPATCHED' => 'Not dispatched',
            'IN_TRANSIT' => 'Trip in progress',
            'OUTSTANDING' => 'Outstanding quantities',
            'ALL_ACCOUNTED' => 'All return quantities resolved (not signed off)',
            'INCONSISTENT' => 'Inconsistent quantities',
            default => (string) $data['tripState'],
        };

        return ($r['legacy'] ?? false) === true ? 'Legacy trip — completed before trip reconciliation · ' . $label : $label;
    }

    private static function header(Worksheet $s, int $row, array $cols): void
    {
        self::put($s, $row, $cols);
        $range = 'A' . $row . ':' . Coordinate::stringFromColumnIndex(count($cols)) . $row;
        $s->getStyle($range)->getFont()->setBold(true);
        $s->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::HEADER_FILL);
        $s->setAutoFilter($range);
    }

    private static function put(Worksheet $s, int $row, array $vals): void
    {
        foreach (array_values($vals) as $i => $v) {
            $s->setCellValue([$i + 1, $row], $v);
        }
    }

    private static function qtyFormat(int $decimals): string
    {
        return $decimals > 0 ? '#,##0.' . str_repeat('0', $decimals) : '#,##0';
    }

    /**
     * Applies the unit's number format per cell, except where the recorded value has more decimals than the unit
     * allows (e.g. 2.5 BAG from an older return): that cell shows 3 decimals, so Excel never rounds a recorded figure.
     */
    private static function formatQtyCells(Worksheet $s, int $row, string $fromCol, string $toCol, int $decimals): void
    {
        for ($c = Coordinate::columnIndexFromString($fromCol); $c <= Coordinate::columnIndexFromString($toCol); $c++) {
            $v = $s->getCell([$c, $row])->getValue();
            $fits = !is_numeric($v) || abs(round((float) $v, $decimals) - (float) $v) < 0.0000001;
            $s->getStyle([$c, $row])->getNumberFormat()->setFormatCode(self::qtyFormat($fits ? $decimals : 3));
        }
    }

    private static function ist(?string $utc): string
    {
        if ($utc === null || $utc === '') {
            return '';
        }

        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('d M Y H:i');
    }
}
