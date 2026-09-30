# Operations runbook

Host: Hostinger shared hosting, account `u339720665`, SSH alias `sadms-hostinger`. Root: `/home/u339720665/domains/sadms.shop/` — `public_html/` (web root: SPA `index.html`, `assets/`, `index.php`, `uploads/`), `src/` (API code), `.env` (secrets; never in the web root), `storage/pod_evidence/` (private proof-of-delivery files), `db_backups/`, `~/backups/`.

## Routine
| What | How |
|---|---|
| Is it up? | `curl -s -o /dev/null -w '%{http_code}' https://sadms.shop/` → 200; `curl https://sadms.shop/api/v1/auth/me` → 401 JSON (not HTML) |
| Errors | `~/domains/sadms.shop/error_log` (PHP), hPanel logs |
| Deploy / rollback | `docs/DEPLOYMENT.md` |
| Schema changes | `apps/api-php/database/MIGRATIONS.md` (ledger) — never assume a file ran because it exists |
| Local tests | `apps/api-php/scripts/run_backend_tests.sh` (**sequential only**); `cd apps/web && npx vitest run && npx tsc --noEmit` |

## Backups (verified 2026-09-21)
* **Daily database + POD evidence:** `scripts/backup_pod.sh`, scheduled in hPanel Cron Jobs (`crontab` is not available in SSH). Output `~/backups/pod_automated/YYYY-MM-DD/{sadms_db_<ts>.sql.gz, pod_evidence_<ts>.tar.gz, manifest_<ts>.txt}`; `mysqldump --single-transaction`; SHA-256 in the manifest. See `apps/api-php/docs/POD_BACKUP_RECOVERY.md`.
* **Uploaded images (`public_html/uploads`, ~290 MB):** NOT covered by the daily job. Use `scripts/backup_uploads.sh` (weekly; retention 8 weeks). *Package P7.*
* **Off-host copy:** none today — the backups share the hosting account. Owner decision pending.
* **Before every deploy / migration:** take a fresh dump (`mysqldump --single-transaction --routines`) and copy the files being replaced.
* **Retention:** the daily sets are not pruned automatically (38 MB / 11 days on 2026-09-21).

## Restore (never restore an old dump over live data)
1. **Rehearse first, regularly:** `scripts/restore_drill.sh <dump.sql.gz> --manifest <manifest>` on a workstation/container (`docker run mariadb:11.8`), monthly. It verifies the checksum, restores into a scratch database, checks tables/FKs and prints row counts, then drops it. Rehearsed on 2026-09-21: 2 MB dump → 54 tables in ~1 s, row counts consistent with live.
2. **One file lost** (a POD photo): extract just that file from the newest archive (see POD_BACKUP_RECOVERY.md A).
3. **Some rows lost/corrupt:** restore into a **scratch** database, extract the specific rows, cross-check against current data, re-insert with a reviewed scoped statement (POD_BACKUP_RECOVERY.md B). Never `DROP`/`REPLACE` a live table.
4. **Total loss:** restore the latest verified dump into a fresh DB, then the evidence archive and uploads; accept the gap since the backup timestamp; verify the app boots against it; re-check `storage/pod_evidence/.htaccess`.

## Schema migrations
Apply by hand, one file at a time, in filename order, after a backup; each file is idempotent. Guarded rollbacks live in `database/rollbacks/` (they refuse once the feature holds data). After applying, re-run the reconciliation (structure comparison against `SHOW CREATE TABLE`) and update `MIGRATIONS.md`. **M2 (`2026_09_14_vehicle_plan_replan_release_state`) drops and re-adds a CHECK constraint (DDL is not transactional) — run the precheck in its package and apply in a quiet moment.**

## Testing discipline (learned the hard way)
* Backend suites share throwaway databases and start `php -S` servers on **fixed ports** whose workers survive the test process. Overlapping runs, or a stale server, make later runs talk to the wrong database and produce failures that look like product bugs. Use `scripts/run_backend_tests.sh`; it runs strictly one file at a time and kills stray servers.
* The production stack is **PHP 8.2.33 + MariaDB 11.8.9**. Run the suite there before a release (`docker build` the `sadms-php82` image from `.release-audit/release-packages/rehearsal/Dockerfile`, `mariadb:11.8` on a shared network; the tests' bare `mysql` calls need the wrapper the Dockerfile installs).
* A vitest "negative" assertion is only meaningful if it waits for the data to render first (a heading appears before the data does). Prove important guards with a negative control: disable the guard and watch the test fail.

## Capabilities (feature switches)
Mutation routes for closure, returns and re-planning are enabled by one line pair each in `src/routes.php` (route + `Capabilities::enable`). To switch a feature off, restore the previous `routes.php`; the UI hides the control automatically.

## Known limits
Uploads/backups on the same host; documents render seller details live (a saved change reprints old documents); the logo is stored but not printed on PDFs; `retailers.outstanding_amount` is a running total of delivered value (see the credit-note decision paper).
