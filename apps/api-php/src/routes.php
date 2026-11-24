<?php declare(strict_types=1);

/**
 * The complete API surface, on one screen.
 *
 * The third argument is the roles allowed. An empty array means the route is
 * public; `['*']` means any signed-in user, scoped inside the handler.
 * Keeping this in one file is deliberate — "is anything unprotected?" should
 * be answerable by reading, not by auditing every controller.
 *
 * @var App\Core\Router $router
 */

use App\Http\Controllers\AssistantController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BeatChangeRequestController;
use App\Http\Controllers\CaSalesExportController;
use App\Http\Controllers\IncentiveController;
use App\Http\Controllers\MastersController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\CreditNoteController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeliveryReconciliationController;
use App\Http\Controllers\DeliveryReturnController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\DriverController;
use App\Http\Controllers\GodownController;
use App\Http\Controllers\DeliveryOutcomeController;
use App\Http\Controllers\DriverPortalController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderExportController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PaymentSettingsController;
use App\Http\Controllers\VehiclePlanningSettingsController;
use App\Http\Controllers\PaymentReportController;
use App\Http\Controllers\RefundController;
use App\Http\Controllers\PodEvidenceController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\RateChangeRequestController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RetailerController;
use App\Http\Controllers\SalesExecutiveController;
use App\Http\Controllers\SalesReportController;
use App\Http\Controllers\ShopOrderReportController;
use App\Http\Controllers\TallyAgentController;
use App\Http\Controllers\TallySyncController;
use App\Http\Controllers\TripStockReconciliationController;
use App\Http\Controllers\TripLoadingController;
use App\Http\Controllers\UploadController;
use App\Http\Controllers\VehicleController;
use App\Http\Controllers\VehiclePlanController;
use App\Http\Controllers\VehiclePlanSummaryController;

$auth = new AuthController();

// ---- Public -----------------------------------------------------------
$router->post('/auth/login', [$auth, 'login']);
$router->post('/auth/refresh', [$auth, 'refresh']);
$router->post('/auth/logout', [$auth, 'logout']);

// ---- Authenticated ----------------------------------------------------
$router->get('/auth/me', [$auth, 'me'], ['*']);
$router->post('/auth/logout-all', [$auth, 'logoutAll'], ['*']);
$router->post('/auth/change-password', [$auth, 'changePassword'], ['*']);

// ---- Masters ----------------------------------------------------------
// Nine resources, identical shape. Read is open to staff; writes are admin
// only. `/options` is declared BEFORE `/{id}` or the literal path is
// swallowed by the parameter and returns "invalid identifier".
$masters = ['categories', 'brands', 'units', 'tax-rates', 'areas', 'routes',
            'price-lists', 'banners', 'offers'];

foreach ($masters as $resource) {
    $crud = static fn (string $method) => static function ($request, $params) use ($resource, $method) {
        MastersController::for($resource)->{$method}($request, $params);
    };

    $router->get("/masters/$resource/options", $crud('options'), ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
    $router->get("/masters/$resource", $crud('index'), ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
    $router->get("/masters/$resource/{id}", $crud('show'), ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
    $router->post("/masters/$resource", $crud('store'), ['SUPER_ADMIN']);
    $router->patch("/masters/$resource/{id}", $crud('update'), ['SUPER_ADMIN']);
    $router->delete("/masters/$resource/{id}", $crud('destroy'), ['SUPER_ADMIN']);
}

// ---- Products ---------------------------------------------------------
$products = new ProductController();
$router->get('/products', [$products, 'index'], ['SUPER_ADMIN', 'SALES_EXECUTIVE', 'RETAILER']);
$router->get('/products/{id}', [$products, 'show'], ['SUPER_ADMIN', 'SALES_EXECUTIVE', 'RETAILER']);
$router->post('/products', [$products, 'store'], ['SUPER_ADMIN']);
$router->patch('/products/{id}', [$products, 'update'], ['SUPER_ADMIN']);
$router->post('/products/{id}/stock', [$products, 'adjustStock'], ['SUPER_ADMIN']);
$router->get('/products/{id}/stock-movements', [$products, 'stockMovements'], ['SUPER_ADMIN']);
$router->delete('/products/{id}', [$products, 'destroy'], ['SUPER_ADMIN']);

// ---- Vehicles (Vehicle Planning Phase 1 — Vehicle Master only) --------
// SUPER_ADMIN only for every verb, including read — see VehicleController's
// own docblock for why this is narrower than the Masters read convention.
// `update` is PATCH, not PUT: the Router has no PUT verb, and every other
// resource in this API (Masters, Products, Retailers, Sales Executives)
// already updates via PATCH — this follows that, not a literal PUT.
$vehicles = new VehicleController();
$router->get('/vehicles/options', [$vehicles, 'options'], ['SUPER_ADMIN']);
$router->get('/vehicles', [$vehicles, 'index'], ['SUPER_ADMIN']);
$router->get('/vehicles/{id}', [$vehicles, 'show'], ['SUPER_ADMIN']);
$router->post('/vehicles', [$vehicles, 'store'], ['SUPER_ADMIN']);
$router->patch('/vehicles/{id}', [$vehicles, 'update'], ['SUPER_ADMIN']);
$router->delete('/vehicles/{id}', [$vehicles, 'destroy'], ['SUPER_ADMIN']);

// ---- Drivers (Vehicle Planning Phase 5A — Driver Master only) ---------
// SUPER_ADMIN only for every verb, same reasoning as Vehicles above.
$drivers = new DriverController();
$router->get('/drivers/options', [$drivers, 'options'], ['SUPER_ADMIN']);
$router->get('/drivers', [$drivers, 'index'], ['SUPER_ADMIN']);
$router->get('/drivers/{id}', [$drivers, 'show'], ['SUPER_ADMIN']);
$router->post('/drivers', [$drivers, 'store'], ['SUPER_ADMIN']);
$router->patch('/drivers/{id}', [$drivers, 'update'], ['SUPER_ADMIN']);
$router->post('/drivers/{id}/reset-password', [$drivers, 'resetPassword'], ['SUPER_ADMIN']);
$router->delete('/drivers/{id}', [$drivers, 'destroy'], ['SUPER_ADMIN']);

// ---- Godowns (Vehicle Planning Phase 5E — Dispatch Location Master) ---
// SUPER_ADMIN only, every verb — same reasoning as Vehicles/Drivers above.
// A logistics starting-location master only, not a stock/warehouse model.
$godowns = new GodownController();
$router->get('/godowns/options', [$godowns, 'options'], ['SUPER_ADMIN']);
$router->get('/godowns', [$godowns, 'index'], ['SUPER_ADMIN']);
$router->get('/godowns/{id}', [$godowns, 'show'], ['SUPER_ADMIN']);
$router->post('/godowns', [$godowns, 'store'], ['SUPER_ADMIN']);
$router->patch('/godowns/{id}', [$godowns, 'update'], ['SUPER_ADMIN']);
$router->delete('/godowns/{id}', [$godowns, 'destroy'], ['SUPER_ADMIN']);

// ---- Vehicle Plans (Vehicle Planning Phase 2 — business logic) --------
// SUPER_ADMIN only, every verb — same reasoning as Vehicles above. Stops at
// PLANNED: no dispatch route exists yet, and none of these handlers ever
// touch order status, stock, or invoices (that stays OrderService's job,
// wired up in a future phase by looping its own transition() once per
// member order). /eligible-orders is declared before /{id} — both are two
// path segments, so the literal would otherwise be swallowed by the
// parameter, the same reason /orders/queue/pending precedes /orders/{id}.
$vehiclePlans = new VehiclePlanController();
$router->get('/vehicle-plans/eligible-orders', [$vehiclePlans, 'eligibleOrders'], ['SUPER_ADMIN']);
$router->get('/vehicle-plans/eligible-salespersons', [$vehiclePlans, 'eligibleSalespersons'], ['SUPER_ADMIN']);
$router->get('/vehicle-plans', [$vehiclePlans, 'index'], ['SUPER_ADMIN']);
$router->get('/vehicle-plans/{id}', [$vehiclePlans, 'show'], ['SUPER_ADMIN']);
// Vehicle Planning Phase 6C history-pagination gate — read-only retrieval
// of delivery_events history beyond show()'s own embedded first page. A
// three-segment path, so it never collides with the two-segment
// GET /vehicle-plans/{id} above regardless of route registration order.
$router->get('/vehicle-plans/{id}/delivery-events', [$vehiclePlans, 'deliveryEvents'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans', [$vehiclePlans, 'store'], ['SUPER_ADMIN']);
$router->patch('/vehicle-plans/{id}', [$vehiclePlans, 'update'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/orders', [$vehiclePlans, 'addOrder'], ['SUPER_ADMIN']);
$router->delete('/vehicle-plans/{id}/orders/{orderId}', [$vehiclePlans, 'removeOrder'], ['SUPER_ADMIN']);
// Vehicle Planning Phase 7E3B — "Release Remaining for Re-planning."
$router->post('/vehicle-plans/{id}/orders/{orderId}/release-for-replan', [$vehiclePlans, 'releaseForReplan'], ['SUPER_ADMIN']);
\App\Support\Capabilities::enable(\App\Support\Capabilities::RELEASE_FOR_REPLAN);
$router->patch('/vehicle-plans/{id}/sequence', [$vehiclePlans, 'resequence'], ['SUPER_ADMIN']);
$router->patch('/vehicle-plans/{id}/stops/sequence', [$vehiclePlans, 'resequenceStops'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/plan', [$vehiclePlans, 'plan'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/reopen', [$vehiclePlans, 'reopen'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/cancel', [$vehiclePlans, 'cancel'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/dispatch', [$vehiclePlans, 'dispatch'], ['SUPER_ADMIN']);
// P28d — loading confirmation before dispatch: read the loading state / record one physical count of a PLANNED plan.
// SUPER_ADMIN only. Writes vehicle_plan_loading_checks + _lines and audit_logs only — never stock, orders, invoices or
// payments (dispatch stays their only owner). Three-segment paths, so they never collide with GET /vehicle-plans/{id}.
$router->get('/vehicle-plans/{id}/loading-checks', [new TripLoadingController(), 'show'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/loading-checks', [new TripLoadingController(), 'record'], ['SUPER_ADMIN']);
// Vehicle Planning Phase 6D1 — DISPATCHED -> COMPLETED, explicit trip
// closure. Never touches orders/delivery_events/stock/invoices/payments/
// outstanding/targets — see VehiclePlanService::complete()'s own doc
// comment.
$router->post('/vehicle-plans/{id}/complete', [$vehiclePlans, 'complete'], ['SUPER_ADMIN']);
// P28a — read-only trip-wise stock reconciliation (planned / delivered / not accepted / returned per trip) and its
// separate Excel report. SUPER_ADMIN only. No write, no audit row. Three-segment paths, so they never collide with
// GET /vehicle-plans/{id}.
$router->get('/vehicle-plans/{id}/stock-reconciliation', [new TripStockReconciliationController(), 'show'], ['SUPER_ADMIN']);
$router->get('/vehicle-plans/{id}/stock-reconciliation/report.xlsx', [new TripStockReconciliationController(), 'export'], ['SUPER_ADMIN']);
// P28b — trip-level physical receipt (saleable restocked once, damaged held). SUPER_ADMIN only. Writes
// delivery_rejection_returns, products.stock_qty + stock_movements (saleable only), the return_status display cache and
// audit_logs; never invoices, payments, credit notes or order status.
$router->post('/vehicle-plans/{id}/stock-reconciliation/receipts', [new TripStockReconciliationController(), 'receipt'], ['SUPER_ADMIN']);
// P28c — shortages, loss approval, damaged decisions, linked loss recovery, corrections, sign-off / reopen (Super Admin).
$router->post('/vehicle-plans/{id}/stock-reconciliation/shortages', [new TripStockReconciliationController(), 'declareShortage'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/stock-reconciliation/shortages/{shortageId}/withdraw', [new TripStockReconciliationController(), 'withdrawShortage'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/stock-reconciliation/losses', [new TripStockReconciliationController(), 'approveLoss'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/stock-reconciliation/damaged-decisions', [new TripStockReconciliationController(), 'damagedDecision'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/stock-reconciliation/recoveries', [new TripStockReconciliationController(), 'recovery'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/stock-reconciliation/corrections', [new TripStockReconciliationController(), 'correction'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/stock-reconciliation/sign-off', [new TripStockReconciliationController(), 'signOff'], ['SUPER_ADMIN']);
$router->post('/vehicle-plans/{id}/stock-reconciliation/reopen', [new TripStockReconciliationController(), 'reopen'], ['SUPER_ADMIN']);

// ---- Driver Portal (Vehicle Planning Phase 5D read + Phase 6B delivery
// actions) ---------------------------------------------------------------
// DRIVER only, every verb. Entirely separate from the /vehicle-plans block
// above — DriverPortalController/DriverPortalService never call into
// VehiclePlanService. The four POST routes below are the ONLY way a
// DRIVER can ever change an order's status or record a delivery outcome
// — the generic POST /orders/{id}/status endpoint above remains fully
// closed to DRIVER (OrderStatus::PERMITTED_BY_ROLE has no DRIVER key).
$driverPortal = new DriverPortalController();
$router->get('/driver/vehicle-plans', [$driverPortal, 'index'], ['DRIVER']);
$router->get('/driver/vehicle-plans/{id}', [$driverPortal, 'show'], ['DRIVER']);
$router->post('/driver/vehicle-plans/{id}/stops/{stopId}/arrived', [$driverPortal, 'arrived'], ['DRIVER']);
$router->post('/driver/vehicle-plans/{id}/orders/{orderId}/delivered', [$driverPortal, 'delivered'], ['DRIVER']);
$router->post('/driver/vehicle-plans/{id}/orders/{orderId}/failed', [$driverPortal, 'failed'], ['DRIVER']);
$router->post('/driver/vehicle-plans/{id}/orders/{orderId}/skipped', [$driverPortal, 'skipped'], ['DRIVER']);
// P21 — the Delivered screen (Full / Partial / Cancel Delivery + payment choice). Same DRIVER-only, own-trip scoping
// as the routes above; the older delivered/failed/skipped routes stay for app versions still in use.
$router->post('/driver/vehicle-plans/{id}/orders/{orderId}/delivery-quote', [$driverPortal, 'deliveryQuote'], ['DRIVER']);
$router->post('/driver/vehicle-plans/{id}/orders/{orderId}/complete-delivery', [$driverPortal, 'completeDelivery'], ['DRIVER']);

// ---- Proof of Delivery evidence (Vehicle Planning Phase 6E1 — storage/
// metadata/staging/finalization/authenticated viewing foundation only; no
// Driver capture UI or Admin review UI yet) --------------------------------
// Entirely additive: none of the four routes above are touched, and none
// of these four ever call OrderService or any DriverPortalService
// delivery-write method. /evidence/{evidenceId}/view is intentionally
// OUTSIDE the /driver prefix — both SUPER_ADMIN and DRIVER may reach it,
// with PodEvidenceService::authorizeAndLoadForView() branching the actual
// authorization by role internally, the same shape DocumentController
// already uses for its own role-open, internally-scoped routes.
$podEvidence = new PodEvidenceController();
$router->post('/driver/vehicle-plans/{id}/orders/{orderId}/evidence', [$podEvidence, 'stage'], ['DRIVER']);
$router->post('/driver/evidence/{evidenceId}/finalize', [$podEvidence, 'finalize'], ['DRIVER']);
// DELIVERED-only recovery lookup — see PodEvidenceService's own top-of-file
// doc comment for why FAILED/SKIPPED have no safe equivalent.
$router->get('/driver/vehicle-plans/{id}/orders/{orderId}/delivered-event', [$podEvidence, 'resolveDeliveredEvent'], ['DRIVER']);
$router->get('/evidence/{evidenceId}/view', [$podEvidence, 'view'], ['SUPER_ADMIN', 'DRIVER']);
// Admin POD review — Vehicle Planning Phase 6E3. Read-only metadata only
// (never the image bytes themselves, which stay on /evidence/{id}/view
// above); SUPER_ADMIN only, never DRIVER — a Driver has no reason to read
// another delivery's evidence metadata through this route.
$router->get('/vehicle-plans/{id}/orders/{orderId}/pod-evidence', [$podEvidence, 'adminEvidence'], ['SUPER_ADMIN']);
// Vehicle Planning Phase 6E3B — Admin discoverability from Orders/Order
// Detail, for a Delivered order that may no longer have an active
// vehicle-plan membership. Same underlying read-only logic, no planId
// required; see PodEvidenceService::adminEvidenceForOrderOnly().
$router->get('/orders/{orderId}/pod-evidence', [$podEvidence, 'adminEvidenceForOrder'], ['SUPER_ADMIN']);

// Vehicle Planning Phase 7E1 — read-only Admin delivery reconciliation
// (quantity-level delivered/closed/remaining + full attempt history +
// closure history). SUPER_ADMIN only, never DRIVER — matching every route
// immediately above. Entirely read-only: DeliveryReconciliationService's
// own show()-serving method calls no OrderService/VehiclePlanService/
// DriverPortalService write path.
$router->get('/orders/{id}/delivery-reconciliation', [new DeliveryReconciliationController(), 'show'], ['SUPER_ADMIN']);
// Vehicle Planning Phase 7E4 — permanent shortfall closure. SUPER_ADMIN
// only. Writes only to partial_delivery_closures and audit_logs — no
// stock/invoice/payment/vehicle-plan mutation.
$router->post('/orders/{id}/delivery-reconciliation/close-remaining', [new DeliveryReconciliationController(), 'closeRemaining'], ['SUPER_ADMIN']);
\App\Support\Capabilities::enable(\App\Support\Capabilities::CLOSE_REMAINING);
// Vehicle Planning Phase 7F2 — physical rejected-return / write-off
// confirmation. SUPER_ADMIN only. Writes delivery_rejection_returns,
// products.stock_qty (RESTOCK only), stock_movements, delivery_event_items.return_status
// (display cache), and audit_logs — no invoice/payment/vehicle-plan
// mutation, no order status change.
$router->post('/orders/{id}/delivery-reconciliation/returns', [new DeliveryReturnController(), 'receiveReturn'], ['SUPER_ADMIN']);
\App\Support\Capabilities::enable(\App\Support\Capabilities::RECEIVE_RETURN);
// Vehicle Planning Phase 7G1 — read-only credit-note eligibility/history.
// SUPER_ADMIN only. Zero write: no credit_notes/credit_note_items mutation,
// no DocumentNumber consumption, no audit row.
$router->get('/orders/{id}/credit-notes', [new CreditNoteController(), 'eligibility'], ['SUPER_ADMIN']);
// Vehicle Planning Phase 7G2 — credit-note issuance. SUPER_ADMIN only.
// Direct-issue-only (no DRAFT row ever written): writes credit_notes +
// credit_note_items, consumes one DocumentNumber, writes one audit row —
// never payments, retailers.outstanding_amount, invoices, stock, or
// delivery/closure tables.
$router->post('/orders/{id}/credit-notes', [new CreditNoteController(), 'issue'], ['SUPER_ADMIN']);
// Vehicle Planning Phase 7G3A — credit-note PDF. SUPER_ADMIN only,
// deliberately NOT the broader ['*'] the other three printable documents
// below use — matches the access level of the two credit-note routes
// immediately above, not the documents/ namespace. Read-only: no
// DocumentNumber consumption, no credit_notes/credit_note_items mutation.
$router->get('/orders/{id}/credit-notes/{creditNoteId}/document.pdf', [new DocumentController(), 'creditNote'], ['SUPER_ADMIN']);
// 2026-09-25 refund register — owner policy: a completed, EXTERNAL cash/bank
// payout, recorded after the fact. No payment gateway, no transfer
// initiated by either route below. SUPER_ADMIN only. Writes only `refunds`
// + `audit_logs` — never payments, orders.paid_amount, credit_notes, or
// retailers.outstanding_amount. The screen shows "Record completed refund"
// and "Correct" only while RECORD_REFUND is enabled here AND a refund is due.
// RECOVERY KILL SWITCH: removing the three lines below disables refund
// mutations only — every balance, limit and history view stays refund-aware.
$router->post('/orders/{id}/refunds', [new RefundController(), 'record'], ['SUPER_ADMIN']);

// P21 — driver delivery outcomes and payment choice for the office; cheque clearance (DeliveryOutcomeController).
$router->get('/orders/{id}/delivery-outcomes', [new DeliveryOutcomeController(), 'outcomes'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->post('/orders/{id}/delivery-collections/{collectionId}/clear', [new DeliveryOutcomeController(), 'clearCheque'], ['SUPER_ADMIN']);
$router->post('/orders/{id}/delivery-collections/{collectionId}/bounce', [new DeliveryOutcomeController(), 'bounceCheque'], ['SUPER_ADMIN']);
$router->post('/orders/{id}/refunds/{refundId}/correct', [new RefundController(), 'correct'], ['SUPER_ADMIN']);
\App\Support\Capabilities::enable(\App\Support\Capabilities::RECORD_REFUND);

// ---- Retailers --------------------------------------------------------
$retailers = new RetailerController();
$router->get('/retailers/options', [$retailers, 'options'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->get('/retailers', [$retailers, 'index'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->get('/retailers/{id}', [$retailers, 'show'], ['SUPER_ADMIN', 'SALES_EXECUTIVE', 'RETAILER']);
$router->post('/retailers', [$retailers, 'store'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->patch('/retailers/{id}', [$retailers, 'update'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->post('/retailers/{id}/addresses', [$retailers, 'addAddress'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->delete('/retailers/{id}', [$retailers, 'destroy'], ['SUPER_ADMIN']);

// ---- Sales executives -------------------------------------------------
$executives = new SalesExecutiveController();
$router->get('/sales-executives/options', [$executives, 'options'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->get('/sales-executives/me/beat-today', [$executives, 'myBeatToday'], ['SALES_EXECUTIVE']);
$router->get('/sales-executives/beat-ownership', [$executives, 'beatOwnership'], ['SUPER_ADMIN']);

// A Sales Executive works one of their own beats at a time; changing which
// one requires SUPER_ADMIN approval. Deliberately its own controller — this
// is not another generic CRUD resource.
$beatChangeRequests = new BeatChangeRequestController();
$router->post('/sales-executives/me/beat-change-requests', [$beatChangeRequests, 'create'], ['SALES_EXECUTIVE']);
$router->get('/sales-executives/beat-change-requests', [$beatChangeRequests, 'index'], ['SUPER_ADMIN']);
$router->patch('/sales-executives/beat-change-requests/{id}/approve', [$beatChangeRequests, 'approve'], ['SUPER_ADMIN']);
$router->patch('/sales-executives/beat-change-requests/{id}/reject', [$beatChangeRequests, 'reject'], ['SUPER_ADMIN']);

$router->get('/sales-executives', [$executives, 'index'], ['SUPER_ADMIN']);
$router->get('/sales-executives/{id}', [$executives, 'show'], ['SUPER_ADMIN']);
// An executive reaches this for their own figures; the handler checks the id.
$router->get('/sales-executives/{id}/product-sales', [$executives, 'productSales'],
    ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->post('/sales-executives', [$executives, 'store'], ['SUPER_ADMIN']);
$router->patch('/sales-executives/{id}', [$executives, 'update'], ['SUPER_ADMIN']);
$router->post('/sales-executives/{id}/reset-password', [$executives, 'resetPassword'], ['SUPER_ADMIN']);
$router->delete('/sales-executives/{id}', [$executives, 'destroy'], ['SUPER_ADMIN']);

// ---- Orders -----------------------------------------------------------
// The literal /queue/pending is declared BEFORE /{id}; registered the other
// way round, the parameter swallows it and returns "invalid identifier".
$orders = new OrderController();
// Order-data reads are for the three roles that own orders. DRIVER is deliberately absent (2026-09-29 handover
// finding OBS-1): a driver reaches only the orders on its own trips, through the /driver routes above.
$orderReaders = ['SUPER_ADMIN', 'SALES_EXECUTIVE', 'RETAILER'];
$router->get('/orders/queue/pending', [$orders, 'pendingQueue'], ['SUPER_ADMIN']);
$router->get('/orders', [$orders, 'index'], $orderReaders);
$router->get('/orders/{id}', [$orders, 'show'], $orderReaders);
$router->post('/orders', [$orders, 'store'], ['*']);
$router->post('/orders/{id}/status', [$orders, 'transition'], ['*']);
$router->get('/orders/{id}/invoice', [$orders, 'invoice'], $orderReaders);

// ---- Order-specific rate change requests -------------------------------
// A Sales Executive proposes a different rate for one line of their own
// (still-PENDING) order; only a SUPER_ADMIN decides. The admin queue and
// decision routes are separate top-level paths, mirroring how the
// beat-change-request queue sits apart from the beat routes themselves.
$rateChangeRequests = new RateChangeRequestController();
$router->post('/orders/{orderId}/rate-requests', [$rateChangeRequests, 'create'], ['SALES_EXECUTIVE']);
$router->get('/orders/{orderId}/rate-requests', [$rateChangeRequests, 'forOrder'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->get('/rate-requests', [$rateChangeRequests, 'index'], ['SUPER_ADMIN']);
$router->patch('/rate-requests/{id}/approve', [$rateChangeRequests, 'approve'], ['SUPER_ADMIN']);
$router->patch('/rate-requests/{id}/reject', [$rateChangeRequests, 'reject'], ['SUPER_ADMIN']);

// ---- Payments / collection tracking ------------------------------------
// Read is open to any authenticated role — Auth::orderScope() inside
// PaymentController::findOrder() is what actually keeps a Sales Executive
// or Retailer to their own order, the same rule /orders/{id} already uses.
// A Retailer may never add or reverse a payment in V1.
$payments = new PaymentController();
$router->get('/orders/{orderId}/payments', [$payments, 'forOrder'], $orderReaders);
$router->post('/orders/{orderId}/payments', [$payments, 'store'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->get('/payments', [$payments, 'index'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->post('/payments/{paymentId}/reverse', [$payments, 'reverse'], ['SUPER_ADMIN']);

// ---- Dashboards -------------------------------------------------------
$dashboard = new DashboardController();
$router->get('/dashboard/summary', [$dashboard, 'summary'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
// The retailer gets a page built for the question a shop opens it to ask,
// not a degraded copy of the admin one.
$router->get('/dashboard/my-orders', [$dashboard, 'myOrders'], ['RETAILER']);
$router->get('/dashboard/sales-trend', [$dashboard, 'salesTrend'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->get('/dashboard/top-performers', [$dashboard, 'topPerformers'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->get('/dashboard/target-progress', [$dashboard, 'targetProgress'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);


// ---- Attendance -------------------------------------------------------
// Executives punch their own day — the identity comes from the session, the
// selfie rides in the multipart body. Administrators may read any executive's
// rows and manage targets; targets get their own routes once employee flows
// are proven.
$attendance = new AttendanceController();
$router->get('/attendance/today', [$attendance, 'today'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->get('/attendance/history', [$attendance, 'history'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->post('/attendance/punch-in', [$attendance, 'punchIn'], ['SALES_EXECUTIVE']);
$router->post('/attendance/punch-out', [$attendance, 'punchOut'], ['SALES_EXECUTIVE']);
// Targets are the administrator's half of the module; kept separate so the
// employee routes could be proven before anything that writes targets.
$router->post('/attendance/targets', [$attendance, 'assignTarget'], ['SUPER_ADMIN']);

// ---- Notifications ----------------------------------------------------
$router->get('/notifications', static function ($request, $params): void {
    $items = \App\Core\Database::select(
        'SELECT * FROM notifications WHERE user_id = :u ORDER BY created_at DESC LIMIT 30',
        ['u' => \App\Core\Auth::id()]);
    $unread = (int) \App\Core\Database::scalar(
        'SELECT COUNT(*) FROM notifications WHERE user_id = :u AND read_at IS NULL',
        ['u' => \App\Core\Auth::id()]);

    \App\Core\Response::json(['items' => $items, 'unreadCount' => $unread]);
}, ['*']);

$router->post('/notifications/read', static function ($request, $params): void {
    \App\Core\Database::update('notifications', ['read_at' => \App\Support\Clock::utc()],
        'user_id = :u AND read_at IS NULL', ['u' => \App\Core\Auth::id()]);

    \App\Core\Response::json(['message' => 'All notifications marked as read.']);
}, ['*']);

// ---- Reports ----------------------------------------------------------
// Open to all roles; the engine scopes rows by role inside the query, so a
// retailer calling this sees only their own shop.
$reports = new ReportController();
$router->get('/reports/dimensions', [$reports, 'dimensions'], $orderReaders);
$router->get('/reports/sales', [$reports, 'sales'], $orderReaders);
$router->get('/reports/sales/export.csv', [$reports, 'exportCsv'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);

// ---- Sales Reports page with filters (P34) ----------------------------
// The /reports page's own endpoints: separate retailer/product/category/brand/area/route/salesperson/shop-type/state
// filters, IST periods, CSV + Excel of every matching group. Same roles as the page; SalesReportService re-checks the
// role, takes the company from the session and limits a salesperson to their own orders and option lists. Read-only.
// /reports/sales above is left exactly as it was (Order Summary still reads it).
$salesReport = new SalesReportController();
$router->get('/reports/sales-report', [$salesReport, 'report'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->get('/reports/sales-report/options', [$salesReport, 'options'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->get('/reports/sales-report/export.csv', [$salesReport, 'exportCsv'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->get('/reports/sales-report/export.xlsx', [$salesReport, 'exportXlsx'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);

// A flat, one-row-per-order report — deliberately not a thirteenth
// ReportController dimension (see PaymentReportController's own docblock).
// Retailer is excluded: Payment V1 keeps retailers out of the collection-
// tracking surface entirely, same as the payment routes above.
$router->get('/reports/payment-summary', [new PaymentReportController(), 'summary'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);

// ---- Vehicle Plan Summary (date-wise operational report) --------------
// SUPER_ADMIN only, matching every other /vehicle-plans and /driver route
// in this file — Vehicle Planning has never had a SALES_EXECUTIVE-visible
// surface, and this report is read directly off the same tenant-scoped
// vehicle_plans/vehicle_plan_orders rows those routes already restrict to
// SUPER_ADMIN. Entirely read-only: VehiclePlanSummaryController never calls
// VehiclePlanService and never writes to any table.
$vehiclePlanSummary = new VehiclePlanSummaryController();
$router->get('/reports/vehicle-plan-summary', [$vehiclePlanSummary, 'summary'], ['SUPER_ADMIN']);
$router->get('/reports/vehicle-plan-summary/export.xlsx', [$vehiclePlanSummary, 'export'], ['SUPER_ADMIN']);
// Order Details: Client Report (one row per order) + Detailed Items, and the Client Report's own workbook.
$router->get('/reports/vehicle-plan-summary/order-details', [$vehiclePlanSummary, 'orderDetails'], ['SUPER_ADMIN']);
$router->get('/reports/vehicle-plan-summary/client-report.xlsx', [$vehiclePlanSummary, 'clientReportExport'], ['SUPER_ADMIN']);
$router->get('/reports/vehicle-plan-summary/vehicle-export.xlsx', [$vehiclePlanSummary, 'vehicleExport'], ['SUPER_ADMIN']);

// ---- Shop-wise Order Report (P29) --------------------------------------
// SUPER_ADMIN only (re-checked in ShopOrderReportController and ShopOrderReportService); tenant from the session
// only, a shop of another company is "not found". Entirely read-only: no table is written, not even an audit row.
// Screen and both downloads read through ShopOrderReportService, so their figures cannot differ.
$shopOrders = new ShopOrderReportController();
$router->get('/reports/shop-orders/shops', [$shopOrders, 'shops'], ['SUPER_ADMIN']);
$router->get('/reports/shop-orders', [$shopOrders, 'report'], ['SUPER_ADMIN']);
$router->get('/reports/shop-orders/summary.xlsx', [$shopOrders, 'summaryExport'], ['SUPER_ADMIN']);
$router->get('/reports/shop-orders/details.xlsx', [$shopOrders, 'detailsExport'], ['SUPER_ADMIN']);

// ---- Order Summary detailed export -------------------------------------
// SUPER_ADMIN only — a step above even the admin-and-executive-scoped
// /reports/sales above, per the Order Summary page it belongs to.
$router->get('/order-summary/export.xlsx', [new OrderExportController(), 'export'], ['SUPER_ADMIN']);

// ---- CA / Tally sales export (local build 2026-10-04, not deployed) ----
// SUPER_ADMIN only (re-checked in the controller); tenant from the session only. Reads frozen invoice/line
// values; never writes to invoices/orders/payments/credit notes. Writes only its own export history
// (ca_export_batches / ca_export_batch_invoices). Generating a file and "CA confirmed imported" are separate.
$caExport = new CaSalesExportController();
$router->get('/ca-export/sales/profile', [$caExport, 'profile'], ['SUPER_ADMIN']);
$router->get('/ca-export/sales/preview', [$caExport, 'preview'], ['SUPER_ADMIN']);
$router->get('/ca-export/sales/batches', [$caExport, 'history'], ['SUPER_ADMIN']);
$router->post('/ca-export/sales/batches', [$caExport, 'generate'], ['SUPER_ADMIN']);
$router->get('/ca-export/sales/batches/{id}/download.xlsx', [$caExport, 'download'], ['SUPER_ADMIN']);
$router->post('/ca-export/sales/batches/{id}/confirm-import', [$caExport, 'confirmImported'], ['SUPER_ADMIN']);

// ---- Tally sync agent (release 2026-11-21) -----------------------------
// The agent on the office Tally PC (tools/tally-agent) authenticates with its own revocable token, checked in
// TallyAgentController — these two routes therefore declare NO roles here, take no user session, and reach only the
// token's own tenant's sync queue. Reads invoices/credit notes/payments/refunds; writes only tally_sync_jobs,
// tally_sync_job_deps and the token heartbeat — never any accounting table.
$tallyAgent = new TallyAgentController();
$router->post('/tally-agent/poll', [$tallyAgent, 'poll']);
$router->post('/tally-agent/results', [$tallyAgent, 'results']);
// Tally Sync screen: SUPER_ADMIN only (re-checked in the controller); tenant from the session only.
$tallySync = new TallySyncController();
$router->get('/tally-sync/status', [$tallySync, 'status'], ['SUPER_ADMIN']);
$router->patch('/tally-sync/settings', [$tallySync, 'updateSettings'], ['SUPER_ADMIN']);
$router->post('/tally-sync/plan', [$tallySync, 'plan'], ['SUPER_ADMIN']);
$router->get('/tally-sync/test-file.xml', [$tallySync, 'testFile'], ['SUPER_ADMIN']);
$router->get('/tally-sync/jobs', [$tallySync, 'jobs'], ['SUPER_ADMIN']);
$router->post('/tally-sync/jobs/retry-failed', [$tallySync, 'retryFailed'], ['SUPER_ADMIN']);
$router->get('/tally-sync/jobs/{id}', [$tallySync, 'job'], ['SUPER_ADMIN']);
$router->post('/tally-sync/jobs/{id}/retry', [$tallySync, 'retry'], ['SUPER_ADMIN']);
$router->post('/tally-sync/jobs/{id}/skip', [$tallySync, 'skip'], ['SUPER_ADMIN']);
$router->patch('/tally-sync/jobs/{id}/tally-name', [$tallySync, 'rename'], ['SUPER_ADMIN']);
$router->post('/tally-sync/agent-tokens', [$tallySync, 'createToken'], ['SUPER_ADMIN']);
$router->post('/tally-sync/agent-tokens/{id}/revoke', [$tallySync, 'revokeToken'], ['SUPER_ADMIN']);

// ---- Incentives -------------------------------------------------------
$incentives = new IncentiveController();
$router->get('/incentives/rules/options', static fn ($r, $p) => $incentives->rules()->options($r), ['SUPER_ADMIN']);
$router->get('/incentives/rules', static fn ($r, $p) => $incentives->rules()->index($r), ['SUPER_ADMIN']);
$router->get('/incentives/rules/{id}', static fn ($r, $p) => $incentives->rules()->show($r, $p), ['SUPER_ADMIN']);
$router->get('/incentives/rules/{id}/slabs', [$incentives, 'slabs'], ['SUPER_ADMIN']);
$router->post('/incentives/rules', [$incentives, 'store'], ['SUPER_ADMIN']);
$router->patch('/incentives/rules/{id}', [$incentives, 'update'], ['SUPER_ADMIN']);
$router->delete('/incentives/rules/{id}', static fn ($r, $p) => $incentives->rules()->destroy($r, $p), ['SUPER_ADMIN']);
$router->get('/incentives/calculate', [$incentives, 'calculate'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);
$router->get('/incentives/bag-summary', [$incentives, 'bagSummary'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);

// ---- Printable documents ----------------------------------------------
$documents = new DocumentController();
$router->get('/documents/orders/{id}/invoice.pdf', [$documents, 'invoice'], $orderReaders);
$router->get('/documents/orders/{id}/purchase-order.pdf', [$documents, 'purchaseOrder'], $orderReaders);
$router->get('/documents/orders/{id}/challan.pdf', [$documents, 'challan'], $orderReaders);

// ---- Uploads ----------------------------------------------------------
// Delivery is not routed here: Apache serves /uploads as static files, and
// public/uploads/.htaccess makes that directory non-executable.
// Company settings — the seller identity printed on documents. SUPER_ADMIN
// only, and always the caller's own tenant (no id in the path).
$company = new CompanyController();
// P21 — the business's UPI receiving details (shown to drivers as a payment QR). Tenant from the session only.
$router->get('/payment-settings', [new PaymentSettingsController(), 'show'], ['SUPER_ADMIN']);
$router->patch('/payment-settings', [new PaymentSettingsController(), 'update'], ['SUPER_ADMIN']);
// P35 — this company's "dispatch only through a vehicle plan" switch (off by default). Tenant from the session only.
$router->get('/vehicle-planning-settings', [new VehiclePlanningSettingsController(), 'show'], ['SUPER_ADMIN']);
$router->patch('/vehicle-planning-settings', [new VehiclePlanningSettingsController(), 'update'], ['SUPER_ADMIN']);
$router->get('/company', [$company, 'show'], ['SUPER_ADMIN']);
$router->patch('/company', [$company, 'update'], ['SUPER_ADMIN']);

$uploads = new UploadController();
$router->post('/files/images', [$uploads, 'store'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);

// ---- SADMS Help Assistant (P22) -----------------------------------------
// Guided, read-only help (no AI, no external calls). Writes only its own assistant_* tables; identity, role and
// tenant come from the session, conversation ownership is checked on every call (AssistantService).
$assistant = new AssistantController();
$assistantRoles = ['SUPER_ADMIN', 'SALES_EXECUTIVE', 'DRIVER'];
$router->get('/assistant/bootstrap', [$assistant, 'bootstrap'], $assistantRoles);
$router->patch('/assistant/preferences', [$assistant, 'preferences'], $assistantRoles);
$router->get('/assistant/conversations', [$assistant, 'conversations'], $assistantRoles);
$router->get('/assistant/conversations/{id}', [$assistant, 'show'], $assistantRoles);
$router->delete('/assistant/conversations/{id}', [$assistant, 'destroy'], $assistantRoles);
$router->post('/assistant/ask', [$assistant, 'ask'], $assistantRoles);

// ---- Live updates -----------------------------------------------------
$router->get('/events', [new EventController(), 'stream'], ['*']);
