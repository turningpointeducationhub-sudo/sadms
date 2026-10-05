
---

## P20 + P21 + P21a + P21b — DRIVER DELIVERED SCREEN, PAYMENTS AT THE DOOR, UPI QR, CHEQUE RESERVATION — PRODUCTION DEPLOYMENT — 2026-10-02 (server UTC)

* **Authorized** (owner, 2026-10-02, after phone testing; P21b rule approved): P20 + P21 + P21a + P21b + reversed-payment
  card label. Bundle `P21_RELEASE_2026-10-02/` (SHA256SUMS 0 bad; DIST_MANIFEST 146 files 0 bad; backend 9 files 0 bad).
  No production transaction, order, delivery, payment or setting was created; no demo account/UPI detail copied.
* **Pre-check (stop):** an earlier attempt was halted before any write — office/SE Add Payment could double-record a balance
  covered by a pending driver cheque. Fixed by P21b (approved); concurrency verified locally 309/309 (READ-COMMITTED).
* **Preflight (read-only, 2026-10-01T22:44Z):** index `b84fd560…` (P13); 5 backend files = P18 baseline
  (`backend/EXPECTED_PRODUCTION_BASELINE.sha256`, exact); 4 new files absent; M10 objects absent; `settings` +
  `uq_settings(tenant_id,key)` present, 0 `payments.*` rows; MariaDB 11.8.9 READ-COMMITTED; PHP 8.2.33; 1 tenant;
  0 active payments; live asset listing taken (4,156 assets).
* **Backup** `~/sadms_release_backups/pre_p21_20261002_035012Z/` (mode 700): `db_full.sql.gz` (mysqldump
  --single-transaction, exit 0, "Dump completed", gzip ok, 60/60 tables, stderr empty), `src.tar.gz` (123 files),
  `replaced_files/` (5 files + SHA256SUMS), `public_html/` copy (5,441 files, identical) + `public_html.sha256`,
  `index.html.bak_before_p21` (`b84fd560…`), `counts_before.txt`, `BACKUP_SHA256SUMS`.
* **M10** `2026_10_02_driver_delivery_collections.sql` (sha `31ba77028127d607…`) applied **2026-10-02T03:51:49Z**, exit 0:
  `delivery_collections` (11 constraints, 0 rows), `delivery_events.delivery_outcome`, `delivery_outcome_reason`; 11
  existing events untouched.
* **Backend** staged + `php -l` + hashes verified; installed by copy + atomic `mv`, ≥5 s apart, 03:52:06Z–03:52:32Z:
  4 new files → OrderService → PaymentService → DriverPortalService → DriverPortalController → `routes.php` LAST
  (`f891d32c2b74b7dd…`). API probes normal throughout; new routes answer 401 unauthenticated (registered).
* **Frontend** 119 new assets staged, verified, none pre-existing, installed no-overwrite **03:57:34Z**; all 119 served over
  HTTPS with matching hashes; 23 reused assets identical; 3 debug maps (`query-FnI4vyIi.js.map`, `react-TJwUcDuc.js.map`,
  `xlsx-CkFp8p6R.js.map`) untouched. **`index.html` switched 2026-10-02T03:58:17Z** (atomic rename, guarded on
  `b84fd560…`) → **`58a040ed730787ef6f6d84b62bbd323525af30546b1785c2682b744da2976bf4`**.
* **Verification (non-destructive):** backend 9/9 hashes = package; `src/` vs backup = exactly the 9 files; public_html vs
  backup = index + 119 assets (+1 staff attendance upload meanwhile); maps unchanged; DB counts identical before/after
  (orders 1,254, order_items 2,955, invoices 1,048, payments 4, delivery_events 11, stock_movements 2,665, credit_notes 0,
  settings 0, stock sum unchanged); `verify_p21_readonly.php` (READ ONLY, rolled back) PASS — M10 objects, no dummy UPI,
  office outcome view and driver trip detail build on real data; public `/login` at 390/1280: 200, new bundle, 0 page
  errors, only sadms.shop requested; error_log unchanged (6 old lines). Staging removed.
* **Not verified by me (needs a login):** signed-in admin/driver screens and role refusals — owner runs
  `P21_RELEASE_2026-10-02/post_deploy_readonly_check.sh` (GETs + one read-only quote). Business UPI details not yet set
  (drivers see "contact Admin").
* **Recovery:** frontend → restore `index.html.bak_before_p21`; backend → first resolve `CHEQUE_PENDING` rows, then restore
  `replaced_files/` (`routes.php` first) and remove the 4 new files; never drop `delivery_collections`.

### Result
**SUCCESS.** P20 + P21 + P21a + P21b live; migration M10 applied; no business data changed by the deployment.
