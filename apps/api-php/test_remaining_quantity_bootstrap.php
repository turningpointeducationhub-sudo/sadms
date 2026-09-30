<?php declare(strict_types=1);

/**
 * Shared bootstrap for the Vehicle Planning Phase 7E2A/7E2B (shared
 * remaining-quantity primitive + eligible-order preview) test harness.
 * Reuses test_delivery_reconciliation_bootstrap.php wholesale — same
 * isolated throwaway local MySQL database (sadms_delivery6a_test), same
 * tenant/user/vehicle/product/retailer/order/plan fixtures, same real
 * OrderService/VehiclePlanService/DriverPortalService code, same
 * drcSeedOrderWithItems()/drcDispatch()/drcAsDriver()/drcDeliverAttempt()/
 * drcSeedClosure() helpers this suite builds every fixture with. 7E2A/7E2B
 * ship no new write path of their own (RemainingQuantityService and
 * DeliveryItemProgressService::forOrderItems() are both read-only), so
 * there is nothing new for this bootstrap itself to add beyond loading the
 * new class.
 */

require __DIR__ . '/test_delivery_reconciliation_bootstrap.php';
// RemainingQuantityService.php is already required by
// test_delivery6a_bootstrap.php (Vehicle Planning Phase 7E2C) — requiring
// it again here would fatal with "Cannot redeclare class".
