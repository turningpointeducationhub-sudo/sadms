# P22 + P23 combined release — SADMS Help Assistant + dashboard overflow fix

**Status: READY FOR APPROVAL. NOT DEPLOYED.**

Prepared 2026-10-08. Scope: **sadms.shop only.** coupgrade.com is not touched by anything in this package; every script targets `~/domains/sadms.shop`.

This is the **only** package to deploy. It supersedes the separate `P22_SADMS_HELP_ASSISTANT_2026-10-07` and `P23_TOP_PRODUCTS_OVERFLOW_2026-10-07` packages for deployment. Do **not** upload either of their frontend builds.

## 1. What is deployed

| Part | Content | Identity |
|---|---|---|
| Frontend (the **one** artifact) | `frontend/dist/`: 79 files (`index.html` + 78 assets). Production + P22 + P23. Source maps are kept apart in `frontend/sourcemaps_not_uploaded/` and are not uploaded. | `index.html` **cd58d40b97eea253…**; `frontend/UPLOAD_FILES.sha256` |
| Backend | `backend/files/`: new `src/Assistant/*`, `src/Http/Controllers/AssistantController.php`, `scripts/assistant_purge.php`, `docs/SADMS_HELP_ASSISTANT.md`; modified `src/routes.php` (one import + six `/assistant/*` routes). | `backend/DEPLOY_FILES.sha256` |
| Migration **M11** | `migrations/2026_10_07_ask_sadms_assistant.sql`: creates 4 new tables. No existing table is changed. | sha256 **5ea89068…f5f92** |

The four new tables:

| Table | Holds |
|---|---|
| `assistant_preferences` | Language per user |
| `assistant_conversations` | Owner, title, language, times |
| `assistant_messages` | The user's text or button label and static help answers. Live figures are never stored. |
| `assistant_usage` | Topic, lookup count, outcome, latency. No text. |

There are 3 foreign keys, all with cascade delete: preferences → users, conversations → users, messages → conversations.

**Not included:**

- the other session's undeployed GST rounding work (`Gst.php` and `CaSalesExportService.php` are byte-identical to live);
- any test, tool, seed, synthetic account, fixture or development router;
- any AI key or setting.

The **no-external-AI** statement covers the **Help Assistant** only: it has no AI service, no API key and no outbound requests. Other existing SADMS features keep their usual external resources (for example, map tiles and Google Maps links), unchanged.

## 2. Verification against the live baseline (read-only, 2026-10-08)

All of this was read over one SSH session with a single database connection. Evidence: `evidence/live_inspect.txt`.

- **Backend:** all 88 live `src/*.php` files = the baseline the candidate was built from (`backend/EXPECTED_PRODUCTION_SRC.sha256`). Live `routes.php` is `9836e93c…`. No assistant files are present.
- **Frontend:** live `index.html` is `67e03b42…`. Rebuilding production source reproduces `67e03b42…` exactly.
- **Combined build:** rebuilt from source, it is byte-identical to `frontend/dist/` (all 79 files).
- **Source changes:** against production, only `AppShell.tsx`, `DeliveryFlowSheet.tsx` and `DashboardPage.tsx` change, plus new assistant files. Of the 78 assets, 17 are byte-identical to live and 61 are new names (Vite renames chunks whose imports changed). No live file is overwritten or removed.
- **Database and server:**
  - Database: MariaDB 11.8.9, READ-COMMITTED; `max_user_connections` is **75**.
  - PHP: 8.2.33 with curl, mbstring and pdo_mysql.
  - Migration ledger: **29 rows, no M11**, and no `assistant_*` tables exist.
  - `users.id` is `char(36)` utf8mb4_unicode_ci, which matches M11's foreign keys.
- **Existing data:** no synthetic users in production (0 matching emails). Business UPI details are now set (2 settings rows). `delivery_collections` has 0 rows.

## 3. Test results for this exact candidate

| Suite | Environment | Result |
|---|---|---|
| PHP backend suite (all 78 standalone files) | **fresh MariaDB 11.8 container, empty structures, READ-COMMITTED; PHP 8.2.33 + pdftotext** | **77 / 78 files pass, 1,597 assertions.** One assertion fails, in `test_ca_sales_export.php` (see below). |
| P21 regression (driver collections, UPI QR, pending-cheque reservation, concurrency) | candidate backend, fresh synthetic database | **32/32 + 10/10 + 283/283** |
| Help Assistant scenarios | `APP_ENV=production`, no AI key, PHP network functions disabled | **50 scenarios, 87 checks, 0 failed**; no remote endpoint observed |
| Assistant-failure isolation | assistant tables made unavailable, production mode | **14/14.** The assistant returns a generic "A database error occurred."; orders, payments, retailers, UPI settings, driver trips, CA export preview and dashboard all return 200. |
| Retention clean-up | candidate script | dry run reported 3 conversations / 106 messages over 90 days and 2 usage rows over 400 days; apply deleted exactly those; no orphan messages |
| Frontend (vitest) | combined source | **82 files, 920 / 920**; `tsc` clean |
| Browser (Chromium) | combined build: phones 360/390/412, landscape, tablet, desktop × 3 roles | **296 / 296**, including help inside the Delivered screen keeping typed quantities |
| P23 dashboard width | combined build | 360–1366 px: page = screen width, amounts fully visible. 320 px: 330 px wide, caused by the **header**, which is pre-existing and not part of P23. |
| M11 dry run | exact production DDL of `tenants` / `users` / `schema_migrations` | applies cleanly; re-run is a no-op; 4 tables / 3 foreign keys |
| Full deployment rehearsal | simulated server (PHP 8.2 container, production layout, 64 tables, 29-row ledger) | Steps 1–6 all PASS. M11 re-run safe. Rollback restored `67e03b42…` and `9836e93c…`. `evidence/rehearsal.log` |

**Backend failures, reported separately from P22's results:**

1. **`test_ca_sales_export.php` — 42/43. Belongs to an unrelated release.**
   - The failing check is "rate mismatch … gets a non-blocking warning".
   - The test file is byte-identical (`d38cfe11…`) to the one in the **undeployed GST_ROUNDING_EXPORT_WARNING_RELEASE_2026-10-07**.
   - With that release's code it passes 43/43. Production code (and this candidate) does not have that warning yet.
   - Not a P22/P23 regression. The assertion was **not** weakened.
2. **`test_invoice_timestamp_timezone.php` — passes 10/10 on a fresh database.** It failed only on the shared local test database, because of leftover `vehicle_plan_orders` rows that its clean-up does not remove. This is a test-harness issue in unchanged production code.
3. **`test_delivery6d2.php` — one unconfirmed failure, then 9/9 in every later run (8 consecutive).** In the first fresh run (image without pdftotext), it failed one assertion, which was not captured. The likely cause is check 2b, a timing-sensitive "exactly 7 days ago" boundary that compares PHP time with the database's `NOW()`. It covers unchanged production code (`DriverPortalService`). The P22-specific assertion in that file (route count) passed every time.

In that first run, `test_document_history` and `test_invoice_timestamp_timezone` also failed only their PDF-text steps, because the image lacked `pdftotext`. With `pdftotext` installed, both pass.

## 4. Security and behaviour confirmed

- **Read-only:** no assistant action writes a business table (content checksums of 14 business tables unchanged). Buttons only open existing screens.
- **Fresh permission checks:** every request re-checks the token, that the user is active (a suspended user is refused immediately), the role, and the company. Actions of another role are refused (422) before any lookup. Conversations are private; even the same company's Admin gets 404.
- **Removed access stays removed:** live answers are never stored. History shows "check again", which re-runs under current permissions (tested by moving a shop to another Sales Executive).
- **Database unavailable:** honest "could not check" message, no figures, and the rest of SADMS unaffected (14/14 above).

## 5. Deployment steps (only after the approval in §8)

Server work happens in **one SSH session**, one step at a time; each step must succeed before the next.

1. **Upload** this package to `~/release_staging/P22_P23_COMBINED_RELEASE_2026-10-08/` (mode 700), then `sha256sum -c SHA256SUMS`.
2. `bash tools/1_preflight_readonly.sh` → must print **PREFLIGHT: ALL PASS**. Any FAIL means production changed: **stop**.
3. `bash tools/2_backup_before_release.sh` → prints `~/sadms_release_backups/pre_p22p23_<UTC>/`. The backup contains the database dump, `src.tar.gz`, `routes.php`, `index.html`, the public_html checksum list and business row counts.
4. `bash tools/3_apply_m11.sh` → must print `tables: 4 · foreign keys: 3 · ledger rows for M11: 1 · ledger total: 30`.
5. `bash tools/4_install_backend.sh` → installs each file by atomic rename, `routes.php` last; prints "all installed files = package".
6. `bash tools/5_install_frontend.sh` → adds 61 new assets (17 already identical, none overwritten), then `index.html` → **cd58d40b…** last.
7. `bash tools/6_post_deploy_server_check.sh <backup dir>` → must print **SERVER CHECK: ALL PASS**.
8. The **owner** runs `tools/7_post_deploy_web_check.sh` on their own computer, signed in as Super Admin (see §7).
9. Optional: add a daily cron for `php ~/domains/sadms.shop/scripts/assistant_purge.php --apply` (90-day retention).

No `.env` change is needed. Setting `ASSISTANT_MODE=off` would switch the assistant off without a redeploy.

## 6. Rollback

1. `bash tools/9_rollback.sh <backup dir>` restores `index.html` (`67e03b42…`) and then `routes.php` (`9836e93c…`). Rehearsed successfully.
   - All `/assistant/*` endpoints disappear.
   - New assets and `src/Assistant/*` stay on disk, unreferenced and harmless.
2. **The M11 tables stay in place** (recommended). After rollback nothing uses them, and they hold no business data.
   - `migrations/…ROLLBACK.sql` prints their row counts; its DROP statements are commented out.
   - Drop them only on an explicit owner decision, after taking a backup.
3. To redeploy after a rollback, re-run steps 4–7. M11 is idempotent and the ledger insert is guarded.
   - Expected: after a rollback, step 1 reports the leftover assistant files, tables and ledger row as FAIL.
4. No business table is touched at any point, so orders, payments, deliveries and invoices are unaffected either way.

## 7. Production verification checklist (small, sequential, no test transactions)

The 2026-10-05 burst of requests hit Hostinger's database connection limit. These checks avoid that:

- **One thing at a time.** Never run two checks in parallel. The web check sends about 20 requests, 1 per second.
- **Read-only.** No production test orders, deliveries, payments, cheque actions or settings changes.
- **Super Admin only.** Sales Executive and Driver accounts are single-device, so signing in from a script would sign them out of their phones.

Server side (steps 2 and 7 above): one SSH session, one database connection per script.

Web check (`tools/7_post_deploy_web_check.sh`, owner's computer), in order:

1. Site `index.html` = `cd58d40b…`; `/login` 200; each referenced asset 200.
2. `GET /api/v1/assistant/bootstrap` without sign-in → 401.
3. Sign in as Super Admin (hidden prompt). Then: `GET /orders`, `/payment-settings`, `/ca-export/sales/profile`, `/dashboard/summary` → 200.
4. Help Assistant: enabled, Admin menu has 8 buttons; "UPI setup help" answered from live data.
5. The one test conversation is deleted again (204). This is the script's only write, and it touches assistant tables only.

Then, by hand in the browser, one user at a time:

- **Admin, phone:** dashboard has no sideways scroll; Help → Pending orders; Help → CA/Tally export → This month.
- **A Sales Executive, on their own phone:** Help → My pending orders.
- **A Driver, on their own phone:** Help → Remaining deliveries; open a delivery → Help → close → the screen keeps its entries. Do **not** complete a delivery for testing.

## 8. Approval

Deployment proceeds only when the owner writes, in this conversation, exactly:

> **I approve deployment of P22_P23_COMBINED_RELEASE_2026-10-08 to sadms.shop: migration M11 (4 new assistant tables), the P22 backend files, and the single combined frontend build index.html cd58d40b. Backup first, follow the package steps in order, stop and roll back on any failed check. Do not change coupgrade.com.**

Anything else does not count as approval, including a suggested reply shown at the terminal prompt or the words "Deploy P22 and P23" on their own.

## 9. Change after approval (tooling only)

2026-10-07 18:55Z (UTC), during deployment: the first production preflight stopped at "live src/ = expected baseline".

- **Cause:** this Hostinger account has no `/dev/fd`, so bash process substitution `<(…)` cannot work there.
- **Production had not changed:** a read-only check found all 88 live files byte-identical to the baseline.
- **Fix:** `tools/1_preflight_readonly.sh` and `tools/6_post_deploy_server_check.sh` now compare through temporary files.
- **Proof:** the full sequence and rollback were re-run on the simulated server with `/dev/fd` removed (`evidence/rehearsal_no_devfd.log`).
- **No deployable content changed:** backend files, M11 and frontend checksums are all the same as approved.

2026-10-07 19:0xZ (UTC): `tools/7_post_deploy_web_check.sh` index-hash check fixed (it hashed `$(curl …)`, which drops the trailing newline, and so would have reported a false FAIL). The live site was confirmed to serve exactly `cd58d40b…`.

2026-10-07 19:4xZ (UTC): `tools/7_post_deploy_web_check.sh` fixed for macOS bash 3.2 (`$H…` → `${H}…`: the ellipsis byte was read as part of the variable name and the script crashed at the first check). Re-tested on /bin/bash 3.2 against the local preview: every signed-in check passes; the index-hash check differs there only because the preview injects a shim.
