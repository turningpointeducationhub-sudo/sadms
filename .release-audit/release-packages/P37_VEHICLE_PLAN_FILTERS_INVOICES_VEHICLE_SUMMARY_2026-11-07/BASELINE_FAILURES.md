# Known baseline test failures (not caused by P37)
Measured 2026-11-07 on the pristine P36 tree (`baseline_tree_P36`) and on the P37 tree, same machine, same databases: identical results.
| Suite | pass / fail |
|---|---|
| test_vehicle_plan_admin_driver_snapshot_totals.php | 3 / 21 |
| test_vehicle_plan_order_items.php | 6 / 16 |
| test_vehicle_plan_snapshot_reads.php | 2 / 14 |
| test_vehicle_plan_release.php | 0 / 27 |
| test_vehicle_plan_replan_add.php | 7 / 26 |
| test_vehicle_plan_stops.php | P37 tree 0 / 27; P36 baseline: fatal error at start |
| test_vehicle_plan_detail_previous_plan.php | 0 / 5 |
| test_vehicle_plan_controller.php | hangs (no result) in this environment |
Cause (not investigated further): these suites use shared local databases (sadms_vehicle_plan_test, sadms_stops_test, …) whose schemas are stale. They were not repaired and are not evidence for P37. Other older suites (test_trip_*, test_delivery_*, remaining test_vehicle_plan_*) were not run.
