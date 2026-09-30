# Pre-release backup — 2026-09-24

Taken and verified before any production change in the P2→P10 sequence. No production write was performed
to create these — `mysqldump`/`tar`/`cp` are read operations against the live filesystem/database; nothing
on the server was modified.

## Location (production host, outside any public web root)

`sadms-hostinger:~/sadms_release_backups/pre_release_20260923_180957Z/` — directory mode `700`, every file
mode `600`, owned by `u339720665` only. Not under `public_html/` or any other web-served path; not reachable
over HTTP.

## Timestamp

Captured 2026-09-23 18:09:57Z (matches the directory name). Reconfirmed against production immediately
before capture: `routes.php` sha256 unchanged, 67 `src/` files unchanged, 1 tenant / 54 tables unchanged from
the 2026-09-24 preflight — no drift between preflight and backup.

## Inventory and checksums

| File | Size | sha256 | Contents |
|---|---|---|---|
| `db_u339720665_sadms.sql.gz` | 2,544,352 B | `ae2a246a331265d786850b6ec2a6f30d15b756aa00175e0e1204ab48face0255` | `mysqldump --single-transaction --routines --triggers --events` of `u339720665_sadms` — a consistent InnoDB snapshot, no locking. |
| `src_backend.tar.gz` | 381,897 B | `9bf2f63845850cba642e11588ba0dcbb305d6481703ef1725f27fa507afcbc58` | Complete `src/` (67 PHP files) — every runtime file any of P1/P3/P4/P5/P6/P7/P8/P9/P10 replaces. |
| `database_dir.tar.gz` | 418,865 B | `d1afc257d69920576806f056fbb695e4c1e45fbf83c91ee68e4602664ddb8711` | Complete `database/` (migrations/schema dumps already on the server, 17 entries). |
| `scripts_dir.tar.gz` | 6,795 B | `24bd03ad5f44daeef0f0004cda064b89e570619b60cef400a7ce6b5c6a425045` | Complete `scripts/` (pre-existing `backup_pod.sh`/`POD_BACKUP_RECOVERY.md`). |
| `public_html_frontend.tar.gz` | 382,140,666 B | `23259933e584ea4038be7c5b77b33182597eff0b043344692dedaf2661e239da` | Complete live `public_html/` — `index.html` + all 4,886 asset files (the entry point AND the complete asset set, not `index.html` alone). |
| `env_backup` | 422 B | `a9a043f8cf1b23243379f3b40acfccb71c3931d337dfa20e05ead846171a3873` | Copy of the live `.env` (DB credentials, JWT secret, etc.) — required for recovery. **Contents never printed to any chat output or local file outside this restricted-permission backup.** |
| `SHA256SUMS` | — | — | The six hashes above, in the same form, on the server. |

## Verification performed (all on 2026-09-24, immediately after capture)

* **Database**: downloaded the `.gz` locally (sha256 matched the server-recorded value, confirming lossless
  transfer), restored into a **fresh, disposable** MariaDB 11.8.9 database
  (`sadms_prod_backup_verify_20260923`, dropped immediately after verification) — matching production's own
  engine/version, since the first restore attempt against local MySQL 9.7 failed on a generated-column
  compatibility difference between MySQL and MariaDB (a restore-target engine mismatch, not a defect in the
  backup itself; the MariaDB-matched restore succeeded cleanly). Verified: table count (54, matches),
  complete table list (byte-identical to the live `SHOW TABLES` captured in the preflight), the tenant row
  (identical id/name/slug/active), and row counts on four real business tables — `orders` 941, `invoices`
  788, `retailers` 1014, `users` 23 — every one matching a fresh read-only query against live production at
  verification time. **Restored only into a disposable local database; production and every existing
  dev/test database were left untouched.**
* **`src/`, `database/`, `scripts/`**: extracted on the production host itself and diffed recursively
  against the live directories — zero differences (`diff -rq` exit 0 for all three).
* **`public_html/`**: full recursive extraction+diff proved too slow for the shared host's filesystem
  (thousands of small files); verified instead by live-vs-archive file count (4,887 files, both sides) and a
  direct sha256 comparison of `index.html` extracted from the archive against the live file — identical
  (`115955ce77b6b5828b6aa8525db4a63cf5f2216c7b951d8d960ccc6b0935afda`, which also matches the previously
  recorded 7G4 baseline hash).
* **`.env`**: `diff` against the live file — identical.

## What this does NOT establish

* Account-level hosting quota could not be determined (no `quota` command on this shared host; a full
  `du -sh ~` across all ~20 hosted sites on the account did not complete in reasonable time and was
  cancelled). What IS confirmed: the `sadms.shop` application directory itself is 5.7GB, the database is
  39.7MB, this backup totals ~366MB, and the shared filesystem reports 8.7TB free — none of which is treated
  here as proof of this specific account's own billed quota ceiling, only as evidence that this backup's own
  size is not a practical constraint.
