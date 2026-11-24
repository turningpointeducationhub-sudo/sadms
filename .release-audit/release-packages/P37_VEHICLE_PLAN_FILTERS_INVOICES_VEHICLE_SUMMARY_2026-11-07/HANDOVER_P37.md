# P37 handover (2026-11-07)
Work folder: `.release-audit/work/P37_vehicle_plan_filters_invoices_vehicle_summary` (`tree/` work copy of P36; `baseline_tree_P36/` pristine copy; `build_package_P37.sh`; `preview/` local demo).
Package: `.release-audit/release-packages/P37_VEHICLE_PLAN_FILTERS_INVOICES_VEHICLE_SUMMARY_2026-11-07` (see MANIFEST.md).
Local test database: `sadms_p37_vp_test` (structure of the production schema dump 2026-09-21 + migrations 2026_09_14…2026_10_23, created with utf8mb4_unicode_ci; MySQL 9 needs `SET NAMES … COLLATE utf8mb4_unicode_ci` when loading triggers). Demo database `sadms_p37_demo` (synthetic).
Local preview (not production): web http://127.0.0.1:5181, API http://127.0.0.1:8961 (`preview/router.php`), login admin@demo.test / Demo@12345. Stop: kill `php -S 127.0.0.1:8961` and `vite --port 5181`.
