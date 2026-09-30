# P7 — Operations (new scripts, migration tracking, documentation, backup schedule)

**Purpose.** Separates what already protects production from what this work adds locally, and lists exactly what is still to be installed, verified and configured. Nothing here changes application behaviour, and **nothing has been installed on production or copied off it.**

**2026-09-24 — P7 is PARTIALLY complete, not fully complete.** Only item 9 below (`schema_migrations`
creation + evidence-backed history) has been executed on production. Items 1–8 — cron entry confirmation,
newest-backup-set status check, failure alerting, `backup_uploads.sh` installation + its weekly cron entry,
off-host backup destination, and daily-set retention/pruning — remain explicitly **PENDING owner
decision/action**. Do not treat this package as deployed or closed.

**2026-09-27 update:** re-inspected read-only — daily sets 2026-09-10→09-26 all `status=SUCCESS`; items 1–8 still pending. Concrete recommended setup and the owner details it needs: `../BACKUP_PLAN_2026-09-27.md`. **2026-09-28:** items 3–8 are implemented (not installed) by `../P15_backup_setup/`; `backup_uploads.sh` is superseded there by an incremental encrypted mirror.

## A. Already exists on production (verified read-only 2026-09-21; not created by this work)
| Item | Evidence | Not verified |
|---|---|---|
| Daily automated backup: `~/backups/pod_automated/YYYY-MM-DD/` (~21:30 server time) via `scripts/backup_pod.sh` — consistent `mysqldump --single-transaction`, POD-evidence tar, SHA-256 manifest | 11 daily sets (Sep 10–20), 38 MB total; manifests present | The hPanel Cron Jobs entry itself (`crontab` is unavailable in the SSH shell); whether a failed run alerts anyone; that the newest set has `status=SUCCESS` at any given time |
| A mail relay config on the account (`~/.msmtprc`) | file present | that it is wired to backup/cron failures |

Not covered by anything that exists: `public_html/uploads` (≈290 MB of product/retailer photos), off-host copies, pruning of the daily sets, and a rehearsed restore.

## B. New in this repository (written and tested LOCALLY only — not installed anywhere)
| File | Purpose | Tested |
|---|---|---|
| `scripts/backup_uploads.sh` | weekly verified tar + manifest + retention of `public_html/uploads` | success, checksum-tamper failure, truncated-archive failure, missing-dir failure, retention pruning, byte-identical restore |
| `scripts/restore_drill.sh` | restore a backup into an ISOLATED scratch MariaDB and report row counts | run 2026-09-21 on a real backup in a local container: 1 s, 54 tables, counts consistent; refuses a non-scratch target |
| `scripts/run_backend_tests.sh` | strictly sequential backend suite runner (kills stray `php -S`) — **developer tool, not for the server** | used for every run |
| `database/schema_migrations.sql` | PROPOSED tracking table + 18 verified-applied rows (M1–M5 are recorded only after they are applied) | applied to scratch DBs only |
| `database/MIGRATIONS.md`, `README.md`, `docs/*` | ledger and rewritten operations/deployment docs (originals in `docs/legacy-node/`) | reviewed against the code |

Inventory with hashes:

| File | sha256 |
|---|---|
| `database/MIGRATIONS.md` | `9299f694b68d…` |
| `database/schema_migrations.sql` | `6d46371bffd3…` |
| `scripts/backup_uploads.sh` | `0544538298b8…` |
| `scripts/restore_drill.sh` | `6f33f293e84c…` |
| `scripts/run_backend_tests.sh` | `2791fddc3fa9…` |

## C. What remains — install / verify / configure (all need the owner; none done)
| # | Item | Kind | Who | Status |
|---|---|---|---|---|
| 1 | Confirm in hPanel → Cron Jobs that the daily `backup_pod.sh` entry exists and its command/time | verify | owner | not verified |
| 2 | Confirm the newest set's manifest says `status=SUCCESS` (read-only SSH check can be done on request) | verify | assistant (read-only) / owner | not re-checked since 2026-09-21 |
| 3 | **Failure alerts:** enable hPanel cron output e-mail, or wrap the command so a non-zero exit mails the owner; then prove it with one deliberately failing run in a scratch cron entry | configure + verify | owner | **not configured/verified** |
| 4 | Upload `backup_uploads.sh` to `~/domains/sadms.shop/scripts/` (chmod 700) | install | owner approval | not done |
| 5 | Add the weekly cron entry for it (e.g. Sunday 03:00) and confirm its first manifest | configure + verify | owner | not done |
| 6 | **Off-host storage:** choose a destination the owner controls (e.g. weekly download to an owner-held disk, or a cloud bucket the owner creates) and who performs it | decision + configure | owner | **not decided — nothing is uploaded anywhere; no destination has been used or assumed** |
| 7 | Pruning of the daily sets (currently 38 MB; add a `find … -mtime +N -delete` to the cron line or extend `backup_pod.sh`) | configure | owner | not done |
| 8 | Run `restore_drill.sh` on a workstation against a real backup, monthly | verify | owner | rehearsed once by the assistant on 2026-09-21 (local container) |
| 9 | Create `schema_migrations` (additive, reviewed) | install | owner approval | **DONE 2026-09-24** — see `executed_2026-09-24/` and `DEPLOYMENT_LOG.md`'s own "P7 — SCHEMA_MIGRATIONS TRACKING TABLE" entry. 23 rows: the original 18 (individually reverified against live production, not merely trusted) plus M1–M5 with real execution timestamps and repaired-checksum history for M2/M3. |

Data-handling note: a copy of an existing production backup was downloaded to this workstation, read-only, to run the rehearsals (`/tmp`); it was restored only into local scratch databases and is deleted at the end of the work. It was never uploaded or shared.

## Verification — kept separate
Local (done): the scripts as tabulated in B. Production: not applicable until installed; after items 4–5 the first weekly manifest must show `status=SUCCESS`. Off-host copy and alerts: pending owner decisions (items 3, 6).

## Rollback — three questions
* **Disable future access:** remove the cron entries. * **Restore compatible code:** nothing to restore (no application code). * **Data already written:** backup files are inert; `DROP TABLE schema_migrations` if it was created (nothing depends on it).
