# P28d — deployment log (sadms.shop)

**Owner approval (2026-10-22/23, in chat):** "I approve deployment of P28D_LOADING_CONFIRMATION_2026-10-22 to sadms.shop, as
specified in the final package's MANIFEST §A, including its listed file hashes and recovery conditions." Specifically for the
final 279-file package with index.html a8335be9…, TripLoadingService.php 292eaa57…, M14 aaf99ec0…. Conditions: existing
PLANNED plans need a real loading check (none dispatched to avoid it); no backfill for dispatched/completed trips; emergency
bypass OFF; legacy cancellation exception DISABLED; P28b/P28c safeguards and records preserved; P28c1 NOT deployed separately
(contained in this frontend); P28d only (no P29, no simultaneous deployment — the P29 session confirmed it held all production
and shared-DB activity); no production test transaction; coupgrade.com and the CRM untouched.

Before any change: local package 279/279 checksums OK, file list = SHA256SUMS list, the three approved hashes present in the
files and in MANIFEST §A (SHA256SUMS sha256 7776992b…, MANIFEST.md 3eb61cde…).

| Step | Time (UTC, 2026-10-22) | Result |
|---|---|---|
| Upload | 19:18:14–17 | `~/release_staging/P28D_LOADING_CONFIRMATION_2026-10-22/` (mode 700, umask 077); **279/279 checksums OK on the server**; no `._*` files; SHA256SUMS / MANIFEST / index / TripLoadingService / M14 hashes identical to local |
| 1 Preflight (read-only, fresh) | 19:18:26–28 | **ALL PASS** — live src/ = deployed P28c (100 files, 0 differences); the 6 baselines matched (OrderService d29e7e1a, VehiclePlanService 084c0d04, TripStock service a784d3b3, controller d72a5ea1, VehiclePlanController d3b77b50, routes 9cfeb476); new files absent; index.php 52bb17d4; **index.html = P28c 107f28e4**; 63 assets to add / 0 clashes; **PHP 8.2.34**; php -l ×8; ledger 32; no P28d tables/columns/triggers; trigger rights; control 2026-10-18 04:40:03.111 / ACTIVE / DISABLED. **PLANNED plans (need a real check): 7** — VP/2026-27/00003, 00004, 00011, 00014, 00015, 00016, 00019; DRAFT 1; DISPATCHED 9 |
| 2 Backup | 19:18:36–46 | `~/sadms_release_backups/pre_p28d_20261022_191836Z/` (mode 700) — **BACKUP_SHA256SUMS 15/15 OK (re-verified independently)**; db_full.sql.gz gzip-valid, "Dump completed on 2026-10-22 19:18:37", 77 tables; src.tar.gz 100 PHP files; schema_before_m14.sql; index.html 107f28e4; the 6 replaced files; public_html hash list; business counts; control row; vehicle_plans; planned_plans_at_backup.txt |
| 3 M14 | 19:19:03–04 | aaf99ec0 applied: new tables 3 · new columns 7 · LOADED_CONFIRMED 1 · existing plans unchanged 20 (evidence 0, version ≠ 0: 0) · triggers trg_orders_loading_gate, trg_vp_loading_gate · gate off · bypass windows 0 · **ledger 33** — exactly as EXPECTED |
| 4 Gate ON, then backend | 19:19:14–16 | **loading gate ON 19:19:15.725 (database-enforced) before any file was replaced**; 8 files installed (TripLoadingService, TripLoadingController, OrderService, VehiclePlanService, TripStock service, controller, VehiclePlanController, **routes.php last**); installed = package, mode 644; new code answering after 1 s; bypass windows 0 |
| 5 Frontend | 19:19:21 | 63 assets added (17 identical); index.html 107f28e4 → **a8335be9** last |
| 6 Server check | 19:19:30–33 | **ALL PASS** — 8 installed = package; whole src/ = expected after P28d (102 files, 0 differences); **89 files mode 644, unreadable 0**; no leftovers; index.php unchanged; nothing removed; business counts unchanged (orders 2194, invoices 1973, order_items 5538, payments 5, credit_notes 0, stock_movements 5500, returns 0, expected-back 0, vehicle_plans 20); ledger 32 → 33; M14 present; gate live + both triggers; no bypass window; P28b/P28c control unchanged; existing plans unchanged, no backfill; **HTTP / 200 = a8335be9; entry files + 65 assets 200 with the package's bytes (0 failures)**; loading-check route 401 and dispatch 401 without sign-in |
| 7 Bypass status | 19:19:44 | **OFF**; windows ever 0; dispatches that used a window 0; one log entry: the gate go-live. Nothing changed |
| 8 Retire rollback tool | 19:19:44 / 19:19:53 | dry run: exactly `P28C_TRIP_SHORTAGES_LOSSES_SIGNOFF_2026-10-19/tools/9_rollback.sh` (77d57d6d…), problems 0; `--apply`: renamed to `9_rollback.sh.retired_by_P28D` (bytes unchanged) + `RETIRED_BY_P28D.txt` + archive `~/release_staging/_P28D_retired_rollback_tools/` |
| Live probes (read-only) | 19:20:08 | `/` 200 serving a8335be9; `/api/v1/orders` 401; loading-checks GET 401; dispatch POST 401; **0 error logs changed since the backup**; loading checks 0, bypass windows 0, plans with loading evidence 0; plans DRAFT 1 / PLANNED 7 / DISPATCHED 9 / COMPLETED 1 / CANCELLED 2; control: go-live 2026-10-18 04:40:03.111, writes ACTIVE, legacy exception DISABLED, loading gate 2026-10-22 19:19:15.725 |

Step outputs (in this folder): `deploy_step1_preflight.txt`, `deploy_step2_backup.txt`, `deploy_step2_backup_verify.txt`,
`deploy_step3_m14.txt`, `deploy_step4_backend.txt`, `deploy_step5_frontend.txt`, `deploy_step6_server_check.txt`,
`deploy_step7_bypass_status.txt`, `deploy_step8_dry.txt`, `deploy_step8_apply.txt`, `deploy_live_probes.txt` (its first
control query used wrong column names — a read-only error; re-read correctly below it).

**No incident.** Rollback not needed. Note: the header comment of `tools/3_apply_m14.sh` still says the gate is switched on
"after the backend is installed"; tool 4's code (rehearsed and used) switches it on BEFORE the files — comment only, not changed
(approved package).

**Recovery:** `RECOVERY.md`. No P28d record exists yet, so `tools/9_rollback.sh ~/sadms_release_backups/pre_p28d_20261022_191836Z`
(then `tools/9b_rollback_m14.sh`) remain usable; they refuse as soon as any loading check, bypass window or confirmed dispatch
exists. After that: fix forward; the emergency bypass (`tools/7_loading_bypass.sh enable …`) only with the owner's separate
explicit approval.

**Not performed by Claude:** no signed-in UI check, no order, loading check, dispatch, receipt or other business transaction in
production. Pending (owner, signed in, look only): `POST_DEPLOY_CHECKLIST.md`. Still pending from earlier releases: P28c phone /
Excel / legacy-trip checks; genuine receipt posting and its stock effect (when a real return happens); order-entry unit
precision (separate issue); the D2 "Resolved … or written off" wording choice.

## 2026-10-22 20:21Z — read-only re-check after the P29 attempt (other session)
The P29 session reported: P29 deployed 20:19:28–33Z, its step 5 failed (summary.xlsx 404 for a few seconds), and its guarded
rollback ran 20:20:04–14Z. Independent read-only check by this session (`post_p29_rollback_check_20261022T2021Z.txt`): staged P28d package 279/279 OK;
`tools/6_post_deploy_server_check.sh` **ALL PASS** — src/ = P28d (102 files, 0 differences, no extra files), index.html
a8335be9 with all 65 entry files + assets byte-exact over HTTP, M14 + both triggers, gate live since 19:19:15.725, bypass OFF
(0 windows ever), control 2026-10-18 04:40:03.111 / ACTIVE / DISABLED, business counts unchanged, no loading evidence.
P28c tools/9_rollback.sh still retired (the dry-run count includes "already retired"). P28d unaffected.

## Post-deployment checks (owner, signed in, look only) — recorded 2026-10-23
Evidence basis: **desktop** observations are screenshot-supported (screenshots taken by the owner; they are held by the owner
and are not copied into this package); **phone** observations are owner-reported. Claude did not sign in or view these screens.
Nothing was submitted in production by these checks.

| # (POST_DEPLOY_CHECKLIST) | Check | Result | Basis | By |
|---|---|---|---|---|
| 1 | Plan PLANNED before go-live: VP/2026-27/00016 (desktop) | **Passed** — Loading check card "Loading not checked", dispatch-blocked explanation shown, **Dispatch Vehicle disabled** | Screenshot-supported | Owner, 2026-10-23 |
| 2 | Trip already out: VP/2026-27/00018 (desktop) | **Passed** — "Loading not recorded" because it was dispatched before loading confirmation started; no loading check | Screenshot-supported | Owner, 2026-10-23 |
| 5 (part) | Phone: loading screens | **Passed (owner-reported)** — the owner confirmed the loading screens display correctly on the phone. The count form as one card per line and the dispatch review need a real loading/dispatch and remain pending with items 3–4 | Owner-reported | Owner, 2026-10-23 |
| P28c1 fixes (in this frontend) | SO/01724 Receive Rejected Return (desktop) | **Passed** — opening wording says restocked or held as damaged (no "written off"); choices **Restock** and **Damaged (held)**; product names appear once. Closed without submitting | Screenshot-supported | Owner, 2026-10-23 |
| 3 | First real Confirm Loaded Quantities (Matched / Short, history, dispatch review) | **Pending** — normal business use only | — | — |
| 4 | Real dispatch with a confirmed check: trip label, one stock deduction per line, one invoice per order | **Pending** — normal business use only | — | — |
| 6 | Emergency bypass OFF | Verified on the server by Claude at deployment (19:19:44Z) and again at 20:21Z (0 windows ever) | Server tool output | Claude, 2026-10-22 |

Still pending and **not** changed by these checks: genuine receipt posting and its actual stock effect (when a real return is
posted); P28c checklist items not covered above (P28c phone product cards, Excel wording / History sheet, legacy-trip label,
completed-trip Sign off); order-entry unit precision; the D2 "Resolved … or written off" wording choice. Documentation update
only — not a further deployment approval.

## 2026-10-22 20:51Z — P29 deployed on top of P28d (other session): read-only P28d re-check
The P29 session reported P29 installed 20:49:40–20:50:19Z (backup `~/sadms_release_backups/pre_p29_20261022_204929Z`), live
routes.php 05dd55a2, index.html 97b00049, src 104 files. Independent read-only check by this session (`post_p29_deploy_check_20261022T2051Z.txt`):
* **P28d preserved.** 7 of the 8 P28d backend files byte-identical (TripLoadingService 292eaa57, TripLoadingController 02c84b5b,
  OrderService 8973eccf, VehiclePlanService 1d83bc62, TripStock service a2c9e548, controller 74ea1148, VehiclePlanController
  84e1586b); 101 of P28d's 102 PHP files match; only differences: routes.php (P29, **additive only** — one `use` line and four
  SUPER_ADMIN read-only report routes; the P28d dispatch and both loading-check routes are unchanged) and P29's 2 new files.
* M14 + both triggers present; loading gate live since 19:19:15.725; emergency bypass OFF (0 windows ever); P28b/P28c control
  2026-10-18 04:40:03.111 / ACTIVE / DISABLED; business counts unchanged; 20/20 plans unchanged; P28d HTTP assets (65) 200 with
  the package's bytes; P28d routes 401 without sign-in. The four tools/6 FAIL lines are exactly the expected P29 differences
  (routes.php, src count, index.html, HTTP / body) — P28d's tool 6 checks for P28d alone.
* **Recovery order from now on:** P29's `tools/9_rollback.sh` must run (and pass) **before** P28d's `tools/9_rollback.sh`. P28d's
  rollback has no guard against a P29 install: run first, it would restore P28c files/index and then stop with "src/ is not the
  P28c state" (P29 files left). P28d's rollback still refuses once any P28d record exists (fix forward).
  (`RECOVERY.md` is checksummed and left unchanged; this entry is the record.)

## 2026-10-23 — reconciliation of the P29 attempts (as they affect P28d's production record)
Sources: the P29 session's records (`../P29_SHOP_ORDER_REPORT_2026-10-23/DEPLOYMENT_LOG.md`, `../P29_ATTEMPT1_STOPPED_AT_PREFLIGHT_2026-10-22.md`,
`../P29_ATTEMPT2_ROLLED_BACK_2026-10-22.md`, their server logs), this session's coordination messages and its own read-only
checks. The owner's P29 approvals were given in the P29 session; this session did not see their text and records them as the
P29 records state them. "Attempt 3" in the P29 log = the third upload; only attempts 2 and 3 changed the live application.

| P29 attempt | On the server (UTC, 2026-10-22) | Live application changed? | Outcome | Approval covering it (per P29 records) | P28d check by this session |
|---|---|---|---|---|---|
| 1 | upload 20:11; step 1 preflight 20:11:39 **FAILED** (CDN 307 self-redirect on unknown paths) | **No** (staging folder only; no backup taken) | stopped; staged copy kept as `…attempt1_stopped_at_preflight` | owner's exact P29 MANIFEST §A | public HTTP only: P28d intact (index a8335be9, 63 assets byte-exact) |
| 2 | upload 20:18; preflight 20:19:05 PASS; backup `pre_p29_20261022_201917Z`; backend 20:19:28; frontend 20:19:33; check 20:19:38 **FAILED** (`summary.xlsx` 404); P29 rollback 20:20:04–14 | **Yes, ~46 s** (P29 code 20:19:28–20:20:14; P29 index ~31 s) | rolled back to exactly P28d; 65 unreferenced P29 assets and the backup remain (harmless) | same §A, plus the owner's retry decision after attempt 1 ("fix the tools' HTTP checks for the CDN self-redirect, rehearse, retry"); application hashes unchanged, only tools changed | 20:21Z tools/6 **ALL PASS** (P28d exactly) |
| 3 | read-only review 20:48:38; upload 20:49:12; preflight 20:49:18 PASS; backup `pre_p29_20261022_204929Z`; backend 20:49:40; frontend 20:50:19; check 20:50:24 **ALL PASS** | **Yes — live now** | P29 deployed (routes 05dd55a2, index 97b00049, src 104) | same §A, plus the owner's decision after attempt 2 approving the step-3 readiness fix, a rehearsal and ONE more attempt | 20:51Z: P28d intact under P29 (7/8 files identical, routes additive; gate, triggers, bypass OFF, control unchanged) |

Verified locally 2026-10-23: the deployed P29 package's application files (ShopOrderReportService 99783de9, ShopOrderReportController
7b55a36f, routes.php 05dd55a2, index.html 97b00049) are exactly the hashes in its §A, and its SHA256SUMS verify. Its §A names no
tool hashes, so the tool changes between attempts were within its wording; they were rehearsed before attempts 2 and 3.
Open point recorded by P29 (not P28d's): the cause of attempt 2's 404 — its attempt-2 note said "most likely a stale PHP worker",
its final log says CDN edges fit better; not proven.
The two earlier entries above ("re-check after the P29 attempt", 20:21Z; "P29 deployed on top of P28d", 20:51Z) refer to attempts 2
and 3 respectively.

## 2026-10-23 — rollback-tool guard prepared (P28D1), NOT installed
`../P28D1_ROLLBACK_GUARD_2026-10-23/` replaces only the staged P28d `tools/9_rollback.sh` (4a49b89b → guarded ad1a30e6) so that it
refuses, changing nothing, while P29 or any later release is installed (rehearsed). Not installed on the server; needs the owner's
approval (its MANIFEST §A). Until then: P29's rollback first, never P28d's while P29 is live.

## 2026-10-23 04:37Z — P28D1 guarded rollback tool INSTALLED (staging only; owner-approved)
Staged `tools/9_rollback.sh` is now the guarded version **ad1a30e6…** (was 4a49b89b…). Original kept as
`tools/9_rollback.sh.superseded_by_P28D1` and in `~/release_staging/_P28D1_superseded_tools/` (checksum verified). Its read-only
`--check` against `~/sadms_release_backups/pre_p28d_20261022_191836Z`: **REFUSED, exit 7** (P29 backups newer; P29 live). No rollback
run, no override used; application, public_html, schema, data and settings unchanged (before/after fingerprints identical).
Details: `../P28D1_ROLLBACK_GUARD_2026-10-23/DEPLOYMENT_LOG.md`.

## 2026-10-23 05:06Z — P29a deployed on top of P29 + P28d (other session): read-only P28d re-check (`post_p29a_deploy_check_20261023T0505Z.txt`)
P29 session reported P29a installed 05:04:44–05:04:57Z (backup `~/sadms_release_backups/pre_p29a_20261023_050432Z`): ShopOrderReportService
be7a8825, ShopOrderReportController e6da03e7, routes.php unchanged 05dd55a2, index.html 18aa5353. This session's read-only check:
* **P28d preserved:** the 7 non-routes P28d files byte-identical; 101 of P28d's 102 PHP files match (differences only P29's routes.php
  and the two P29/P29a report files); M14 + both triggers; gate live since 19:19:15.725; bypass OFF (0 windows ever); control
  ACTIVE / DISABLED unchanged; P28d HTTP assets 65/65 byte-exact; P28d routes 401. tools/6 FAILs = the 4 expected later-release
  differences only.
* **Guarded rollback** (staged ad1a30e6, original 4a49b89b kept, archive checksum OK): `--check` without override → **REFUSED, exit 7**
  (newer backups pre_p29 ×2 and pre_p29a). Rollback order now: P29a → P29 → P28d.
* **Normal business use since go-live (read-only):** 2 orders on no vehicle plan dispatched through the ordinary order path (allowed
  by P28d; 3 SALE movements, 1 invoice each), 3 new PENDING orders, 2 RETURN movements; **no vehicle plan dispatched since go-live,
  0 loading checks, 0 P28d records** — so the first real loading check / plan dispatch is still pending.

## 2026-10-23 — production access by a third session (codex-crm-81, P29b mobile issue), as reported by that session
Before it knew of the coordination rule, codex-crm-81 connected to production read-only (UTC): ~08:19 one attempt blocked (nothing
ran); 08:20:11 file fingerprints (index.html 18aa5353, routes 05dd55a2, src 104); ~08:21 error-log tails; ~08:24 src/*.php and
index.php hashes; ~08:28–08:45 three DB query scripts in READ ONLY transactions (SELECT / information_schema only) about one Sales
Executive's login/order issue (user-authorised in that session). It reports no file, database or setting change and no deployment.
This session did not verify those reads; no P28d state is affected by read-only access. From now on it coordinates before any ssh.

## 2026-10-23 11:39Z — P29b deployed on top of P29a + P29 + P28d (other session): read-only P28d re-check (`post_p29b_deploy_check_20261023T1139Z.txt`)
codex-crm-81 reported P29b installed 11:37:13–11:37:41Z, step 6 ALL PASS (backup `~/sadms_release_backups/pre_p29b_20261023_113658Z`):
OrderService cd5d1019 (preflight required P28d's 8973eccf), OrderController ab0ed361, RetailerController c32ba760, routes.php unchanged
05dd55a2, index.html f6589dba, M15 (ledger 34). This session gave the production all-clear beforehand and did not access production
during it. This session's read-only check:
* **P28d preserved:** 6 of P28d's 8 files byte-identical (TripLoadingService 292eaa57 etc.); OrderService changed by P29b only in
  order creation (optional submission key: 4 lines replaced, 51 added; no P28d dispatch/loading line removed, "loading" references 7/7);
  M14 + both triggers; gate live since 19:19:15.725; bypass OFF (0 windows ever); control ACTIVE / DISABLED; P28d assets 65/65; P28d
  routes 401. tools/6 FAILs = expected later-release differences only (files, index.html, ledger 34 = M14 + P29b's M15).
* **Guarded rollback** (ad1a30e6; original 4a49b89b kept, archive OK): `--check` → **REFUSED, exit 7** (newer backups incl.
  pre_p29b). Rollback order now: P29b → P29a → P29 → P28d.
* **Normal use since go-live (read-only):** 28 orders created or dispatched; stock SALE 44 / RETURN 18 / PURCHASE 1; **0 plans
  dispatched, 0 loading checks, 0 P28d records** — the first real loading check / plan dispatch is still pending.

## 2026-10-24 03:13Z — P32 attempt 1 deployed and ROLLED BACK by another session (codex-crm-97): read-only P28d re-check (`post_p32_rollback_check_20261024T0313Z.txt`)
codex-crm-97 reported P32 attempt 1 rolled back at 03:12:14Z (step 3's functional check did not run on the host, treated as a failure)
and production = P29b; it replaced none of P28d's files, ran no P28d tool 9/9b and opened no bypass window. This session gave the
all-clear beforehand and did not access production during it. This session's read-only check:
* **Live = P29b:** routes 05dd55a2, OrderService cd5d1019, index f6589dba, index.php 52bb17d4, src 104, ledger 34; 6 of P28d's 8 files
  byte-identical (OrderService and routes changed by P29b / P29 only, as before).
* **P28d preserved:** M14 + both triggers; gate live since 19:19:15.725; bypass OFF (0 windows ever); control ACTIVE / DISABLED; P28d
  assets 65/65; P28d routes 401. tools/6 FAILs = the same expected later-release differences as after P29b.
* **Guarded rollback** (ad1a30e6; original kept, archive OK): `--check` → **REFUSED, exit 7** (newer backups pre_p29 ×2, pre_p29a,
  pre_p29b; P32's backup was moved to `rolled_back/` by its rollback). Rollback order unchanged: P29b → P29a → P29 → P28d.
* Still 0 loading checks and 0 plans dispatched since go-live.

## 2026-10-25 13:20Z — P32 deployed (attempt 2, other session codex-crm-97): read-only P28d re-check (`post_p32_deploy_check_20261025T1320Z.txt`)
codex-crm-97 reported P32 live 13:19:28–13:19:46Z, step 5 ALL PASS (backup `~/sadms_release_backups/pre_p32_20261025_131913Z`): index
781610b6, Clock 0711f914, OrderController 36ef2dc0, DashboardController 52dcc759, routes 05dd55a2 unchanged, src 104, ledger 34. None of
P28d's files replaced; no P28d tool 9/9b; no bypass window. This session gave the all-clear and did not access production during it.
* **P28d preserved:** 6 of 8 P28d files byte-identical (OrderService / routes still the P29b / P29 versions); M14 + both triggers; gate
  live since 19:19:15.725; bypass OFF (0 windows ever); control ACTIVE / DISABLED; P28d assets 65/65; P28d routes 401. tools/6 FAILs =
  expected later-release differences only (now also P32's files and index.html).
* **Guarded rollback:** `--check` → **REFUSED, exit 7** (newer backups now include pre_p32). Rollback order: P32 → P29b → P29a → P29 → P28d.
* 7 PLANNED plans; still 0 loading checks and 0 plans dispatched since go-live.

## 2026-10-26 04:02Z — P30 deployed (frontend only, other session codex-crm-81): read-only P28d re-check (`post_p30_deploy_check_20261026T0402Z.txt`)
codex-crm-81 reported P30 (with P31 included) live, steps 1–4 ALL PASS, index 34b59bd7, backup `~/sadms_release_backups/pre_p30_20261026_040002Z`;
no backend or DB change; no P28d tool 9/9b; no bypass window. It did not query the gate/trigger/control state, so this check is that
confirmation. This session gave the all-clear and did not access production during it.
* **Live:** index 34b59bd7, routes 05dd55a2, OrderService cd5d1019, OrderController 36ef2dc0 (P32), index.php 52bb17d4, src 104, ledger 34.
* **P28d preserved:** 6 of 8 P28d files byte-identical (OrderService / routes = P29b / P29 versions); M14 + trg_vp_loading_gate +
  trg_orders_loading_gate; gate live since 2026-10-22 19:19:15.725; bypass OFF (0 windows ever); control ACTIVE / DISABLED; P28d assets
  65/65; P28d routes 401. tools/6 FAILs = expected later-release differences only.
* **Guarded rollback:** `--check` → **REFUSED, exit 7** (newer backups now include pre_p32 and pre_p30). Rollback order: P30 → P32 →
  P29b → P29a → P29 → P28d.
* 7 PLANNED plans; still 0 loading checks and 0 plans dispatched since go-live.

## 2026-10-26 19:53Z — P33 deployed (CA export, other session codex-crm-cc): read-only P28d re-check (`post_p33_deploy_check_20261026T1953Z.txt`)
codex-crm-cc reported P33 live, server check ALL PASS: CaSalesExportWorkbook 4a604295, CaSalesExportService 96f6e85c, CaSalesExportProfile
3d988195, index fd701dcc, routes 05dd55a2 unchanged, no migration, backup `~/sadms_release_backups/pre_p33_20261026_195058Z`; no P28d tool,
no bypass window. This session gave the all-clear and did not access production during it.
* **P28d preserved:** 6 of 8 P28d files byte-identical (OrderService / routes = P29b / P29 versions); M14 + both triggers; gate live since
  2026-10-22 19:19:15.725; bypass OFF (0 windows ever); control ACTIVE / DISABLED; P28d assets 65/65; P28d routes 401; ledger 34. tools/6
  FAILs = expected later-release differences only.
* **Guarded rollback:** `--check` → **REFUSED, exit 7** (newer backups now include pre_p33). Rollback order: P33 → P30 → P32 → P29b → P29a → P29 → P28d.
* 7 PLANNED plans; still 0 loading checks and 0 plans dispatched since go-live.

## 2026-10-28 07:30Z — P34 deployed (Sales Reports filters, other session "SADMS sales report filters"): read-only P28d re-check (`post_p34_deploy_check_20261028T0730Z.txt`)
Reported live 07:28:27Z, server check ALL PASS: SalesReportService 78232093 + SalesReportController a4b1a19b (new), routes.php 05dd55a2 →
d128ec86, index cc3f0626, src 106, ledger 34, backup `~/sadms_release_backups/pre_p34_20261028_072732Z`; no P28d tool, no bypass window.
Before the all-clear this session diffed d128ec86 against 05dd55a2 locally: additions only (1 use line + 4 /reports/sales-report routes),
0 lines removed. This session did not access production during the deployment.
* **P28d preserved:** 6 of 8 P28d files byte-identical; live routes.php still registers TripLoadingController, GET/POST loading-checks,
  dispatch, stock-reconciliation sign-off/reopen; M14 + both triggers; gate live since 2026-10-22 19:19:15.725; bypass OFF (0 windows
  ever); control ACTIVE / DISABLED; P28d route and dispatch 401 without sign-in; assets 65/65. tools/6 FAILs = later-release differences only.
* **Guarded rollback:** `--check` → **REFUSED, exit 7** (newer backups now include pre_p34). Rollback order: P34 → P33 → P30 → P32 → P29b →
  P29a → P29 → P28d.
* 7 PLANNED plans; still 0 loading checks and 0 plans dispatched since go-live.
