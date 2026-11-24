# Pre-existing test failures (kept separate from P36)

| Suite | Failure | On P35 baseline | On P36 | Cause |
|---|---|---|---|---|
| test_ca_sales_export.php | "rate mismatch: line saved at 18% while the product is now 5% gets a non-blocking warning … one warning on INV-1: expected 1, got 0" | fails | fails (unchanged) | belongs to the separate **undeployed GST package**, which is not included in P36 |
| test_invoice_timestamp_timezone.php, check 3 (×2, sessions +00:00 and +05:30) | "BND-1 export date: expected '2026-10-14', got '14-Oct-26'" | fails | **passes** | stale test assertion since P33 (export date became dd-Mmm-yy text). P36 corrects the test only (`evidence/test_diffs/test_invoice_timestamp_timezone.php.diff`); no product change |

Environment note: the shared local DB `sadms_invoice_tz_test` on MySQL 3306 aborts on another session's leftover vehicle-plan
rows (FK). It was not modified; the suite ran on a structure-only copy in this work's own MariaDB container.
