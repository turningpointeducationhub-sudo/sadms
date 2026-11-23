# P22 + P23 combined release — DEPLOYED 2026-10-07 (UTC) / 2026-10-08 (IST)

The owner gave approval in the exact MANIFEST §8 wording.

**Result: SUCCESS.**

- No rollback was needed.
- No business data was changed by the deployment.
- The GST rounding work was **not** deployed.
- coupgrade.com was not touched.

| Step | UTC | Result |
|---|---|---|
| Upload | 18:55 | `~/release_staging/P22_P23_COMBINED_RELEASE_2026-10-08/` (mode 700); 210/210 checksums OK on the server |
| Preflight, 1st run | 18:55 | **Stopped** at "live src/ = expected baseline". Read-only investigation: all 88 live files identical; the cause was the script's `<(…)` (this host has no `/dev/fd`). Nothing had been changed. |
| Tooling fix | 18:56 | Preflight and server check now compare through temporary files. Rehearsed on the simulated server with `/dev/fd` removed (full sequence + rollback). No deployable content changed. |
| Preflight, 2nd run | 18:56 | **ALL PASS**: 88 src = baseline, routes `9836e93c…`, index `67e03b42…`, 29 ledger rows, no assistant files or tables |
| Backup | 18:57:14 | `~/sadms_release_backups/pre_p22p23_20261007_185714Z/` (mode 700): DB dump (64 tables, gzip OK), `src.tar.gz`, `routes.php`, `index.html`, public_html sha list, business counts; BACKUP_SHA256SUMS OK |
| M11 | 18:57:34 | 4 tables, 3 foreign keys, ledger 29 → 30 (sha `5ea89068…`) |
| Backend | 18:57:40–41 | 14 files by atomic rename, `routes.php` last; all = package. Anonymous API 401s confirmed. |
| Frontend | 18:57:51 | 61 assets added, 17 already identical, none overwritten; `index.html` `67e03b42…` → **`cd58d40b…`** |
| Server check | 18:58 | **ALL PASS**: other src unchanged; no public_html file removed; assistant tables + ledger; business counts unchanged (orders 1505, order_items 3690, invoices 1288, payments 4, delivery_collections 0, delivery_events 11, credit_notes 0, refunds 0, retailers 1126, users 24) |
| Anonymous web | 19:0x | Site serves `cd58d40b…` exactly; `/login` and all 4 entry assets 200 (correct types); `/ca-tally-export` 200; `/assistant/bootstrap` and `/assistant/ask` without sign-in → 401 |
| PHP errors | 19:0x | No log file written since 18:57 (no `public_html/error_log`) |
| Retention script | 19:0x | Production dry run: "Would delete: 0 …", exit 0. **Not scheduled**: no crontab on this host; schedules are created in hPanel by the owner. |

**Tooling fix after approval:** `7_post_deploy_web_check.sh` hashed `$(curl …)`, which drops the trailing newline and so gives a false FAIL. It now hashes the raw response; the live index was confirmed `cd58d40b…`.

**Owner steps still to do:**

1. Run `tools/7_post_deploy_web_check.sh` as Super Admin. This is the signed-in part.
2. Do the Sales Executive and Driver browser checks.
3. Add the hPanel cron for the clean-up.
4. The P21 signed-in check, `post_deploy_readonly_check.sh`.

**Rollback** (if ever needed): `bash tools/9_rollback.sh ~/sadms_release_backups/pre_p22p23_20261007_185714Z`.

- It restores only `index.html` and `routes.php`.
- It **never** restores the database dump over newer business data.
- The M11 tables and any assistant data are kept.
