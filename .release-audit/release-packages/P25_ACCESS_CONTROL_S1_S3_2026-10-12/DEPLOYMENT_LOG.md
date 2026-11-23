# P25 — DEPLOYED 2026-10-12 (UTC) / 2026-10-13 (IST)

The owner gave approval in the exact MANIFEST §A wording, confirmed in their own words, with these conditions:
deploy P25 first and finish verifying it before P26; re-check the live baseline right before deploying; no
production test transactions; no historical records changed; historical investigation not approved.

**Result: SUCCESS.**
- No rollback was needed.
- No migration, no business data changed, and no production test transactions.
- coupgrade.com was not touched.

| Step | UTC | Result |
|---|---|---|
| Live baseline, read-only | 19:04:35 | 97/97 live `src/*.php` = `EXPECTED_PRODUCTION_SRC.sha256` (P24); `public_html/index.php` **37231880…**, `RetailerController.php` 2da92862…, `AuthController.php` d08992f6… = baseline; `index.html` 77d24c99… |
| Upload | 19:05 | `~/release_staging/P25_ACCESS_CONTROL_S1_S3_2026-10-12/` (mode 700); 41/41 checksums OK on the server |
| Preflight | 19:05:08 | **ALL PASS** (INFO: P26 not installed; 0 retailer logins with a live session but portal off / shop deleted) |
| Backup | 19:05:17 | `~/sadms_release_backups/pre_p25_20261012_190517Z/` (mode 700): DB dump ("Dump completed", gzip OK), `src.tar.gz`, `replaced_files/` (three baseline files), business counts; BACKUP_SHA256SUMS OK |
| Backend | 19:05:18 | AuthController → **ad154db4…**, RetailerController → **16f6f73f…**, `public_html/index.php` → **52bb17d4…**, by atomic rename, each `php -l` clean; installed files = package |
| Server check | 19:05:18 | **ALL PASS**: only the package files changed; anonymous `/auth/me` 401; counts unchanged (orders 1754, retailers 1199, users 26, refresh_tokens 9226, payments 5, stock_movements 4297); ledger 30 |
| Anonymous web | 19:06:36 | `/login` 200; `/auth/me`, `/retailers`, `/orders`, `/dashboard/my-orders` 401; refresh with an invalid token 401; invalid bearer 401; site still serves 77d24c99…; no error log written since deployment |

**Not verified by me (needs a signed-in session):** see `POST_DEPLOY_CHECKLIST.md`.

**Error log:** `~/.logs/error_log_sadms_shop` has one entry, at 11:43:26 UTC on 12 Oct: a single "Database connection failed
… Operation not permitted", the same kind as the 5 Oct entries. It predates this deployment. Nothing has been written since.

**Rollback** (if ever needed): `bash tools/9_rollback.sh ~/sadms_release_backups/pre_p25_20261012_190517Z`. It restores
`index.php`, then AuthController, then RetailerController. There is no database step. Sessions ended while P25 was
live stay ended. Rolling back P25 does not touch P26's files (rehearsed).

The staging copy is kept, mode 700, so the rollback tool is on the server. `SHA256SUMS` covers the package as uploaded;
`evidence/deployment/` (step logs) was added afterwards.
