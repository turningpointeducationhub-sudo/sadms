# SADMS Handover — Evidence Register

**Package version:** 1.5 · **Inspection date:** 2026-09-29 (production checks 10:50–11:00 UTC; backup re-check and finding-occurrence counts 11:40–11:50 UTC) · **Prepared by:** Turning Point Infotech Pvt. Ltd. (developer), with Claude Code as the documentation assistant.

[← Back to the handover index](README_HANDOVER.md)

This register lists every source used by the handover documents. Other documents cite items as **E01, E02, …**. Paths are relative to the project folder `sfa-oms/` unless shown otherwise.

---

## 1. How to read the evidence

| Label | Meaning |
|---|---|
| **Confirmed (production)** | Observed on the live system during this inspection: public HTTP/TLS/DNS responses, file hashes, job logs, or read-only database counts. |
| **Confirmed (code)** | Read directly in the source code that is byte-identical to production (see E01-c). |
| **Historical report** | Written by the developer during earlier work (release logs, assessments, session notes). Accurate when written; not re-verified unless also listed as confirmed. |
| **Inferred** | A reasonable conclusion from code or data, not tested or observed directly. Always labelled in the documents. |
| **Unknown** | No evidence was available. Listed in the unresolved-questions sections. |

**Version identification.** The project folder is **not a Git repository**. There is no branch or commit. The inspected version is identified by file hashes (SHA-256, first 16 characters shown):

| File | Production = local |
|---|---|
| `apps/api-php/src/routes.php` | `c5aaa4d0d6cfdbad` |
| `public_html/index.html` (live) = `apps/web/dist/index.html` (local build) | `b84fd56096868847` |
| `apps/api-php/public_html/index.php` (front controller) | `3723188058dda596` |
| `apps/api-php/src/Http/Controllers/OrderController.php` | `028b64d3685ed347` |
| `apps/api-php/src/Http/Controllers/VehiclePlanSummaryController.php` | `86d40235d51b1457` |

---

## 2. Production observations made on 2026-09-29 (read-only)

No data, file, schedule or setting was changed. No login to the application was performed; no account was created.

| ID | Observation | Method | Result |
|---|---|---|---|
| **E01-a** | Public site and API respond | HTTPS requests | `https://sadms.shop/` → 200; `/login` → 200 (single-page app); `https://www.sadms.shop/` → 301 to `https://sadms.shop/`; `/api/v1/auth/me` without a token → 401 JSON; `/backup-app/` → 200 |
| **E01-b** | TLS certificate and DNS | `openssl s_client`, `dig` | Let's Encrypt certificate, valid 2026-08-02 → **2026-10-31**; nameservers `ns1/ns2.dns-parking.com`; two A records; **no MX record**; one Google site-verification TXT record present |
| **E01-c** | Backend source parity | SHA-256 of every PHP file under `src/`, `bin/` and the front controller on the server vs the local project | **83 of 83 files identical** (79 `src` + 3 `bin` + `public_html/index.php`) |
| **E01-d** | Runtime versions | `php -v`, `SELECT VERSION()` | PHP **8.2.33** (CLI); MariaDB **11.8.9** |
| **E01-e** | Configuration variable **names** on the server (values not read) | names parsed from `.env` | `APP_ENV, DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS, JWT_SECRET, CORS_ORIGIN, LOGIN_MAX_ATTEMPTS, LOGIN_WINDOW_MINUTES` |
| **E01-f** | Web routing | `public_html/.htaccess` (read) | www→apex redirect; `/api/v1/*` → `index.php`; `/api/v1/uploads/*` → `uploads/`; single-page-app fallback to `index.html`; `index.html` sent with `no-store`; static assets cached 1 year |
| **E01-g** | Upload folders | `du`, `.htaccess`, HTTP | `public_html/uploads` = 325 MB (script execution disabled, directory listing returns 403); `storage/pod_evidence` = 604 KB (outside the web root, all web access denied) |
| **E01-h** | Scheduled jobs | Hostinger per-job logs in `~/.logs/` (the host has no `crontab` command) | Exactly **two** job logs: daily database/proof-of-delivery backup (last run 2026-09-28 21:30 UTC, "completed successfully") and attendance finalisation (last run 2026-09-28 18:45 UTC, "Finalized 2 of 2") |
| **E01-i** | Off-site backup state | presence checks only in `~/sadms-backup/` | Google Drive connection file **present**; monitor ping URLs **empty**; alert e-mail address **set**; deletion switch `PRUNE_ENABLED` **absent**; off-site ledger: latest rows `VERIFIED` at 2026-09-29 08:26–08:41 UTC (daily set 2026-09-28; uploads mirror 1,041 files) |
| **E01-j** | Latest on-server daily backup sets | directory listing | `~/backups/pod_automated/2026-09-26`, `-27`, `-28` |
| **E01-k** | Database summary (counts and set/empty flags only) | read-only SQL (`SET SESSION TRANSACTION READ ONLY`) | See table E01-k below |
| **E01-l** | PHP error log | file timestamp only | last written 2026-09-28 04:52 UTC |
| **E01-m** | Backup re-check at 11:43 UTC | presence checks, masked logs | Still **two** hPanel job logs (no off-site/health job scheduled); `backup.conf` modified 11:36:41 UTC — `HC_OFFSITE_URL` and `HC_HEALTH_URL` now **set**, `ALERT_FROM` set, `HC_PRUNE_URL` empty; a test job named `alerttest` last ran at 11:43:13 UTC with result "ok" (see E50 for the failure test at 11:37 UTC); `PRUNE_ENABLED` absent; retention values 14 / 35 / 12 / 365 configured; latest daily set 2026-09-28 `status=SUCCESS`; latest off-site VERIFIED 08:41 UTC |
| **E01-n** | Occurrence of OBS-2 / OBS-10 / OBS-1 on production | read-only counts | Orders with item-level delivery rows: **0**. Orders cancelled after dispatch: by Sales Executives **11** (3 from Dispatched, 8 from Out for Delivery; 2026-09-04 → 09-17), by Super Admin **157**; all **168** carry an issued tax invoice. Audit rows by driver accounts: delivery and proof actions only; **no document prints** |

**E01-k — database summary on 2026-09-29 (no names or personal data)**

| Measure | Value |
|---|---|
| Tables in the database | 60 |
| `schema_migrations` ledger rows | 27 |
| Company (tenant) record | legal name **set**; GSTIN, PAN, address line 1, city, PIN, logo **empty**; state code 27 |
| Active users by role | Super Admin 1 · Sales Executive 14 · Driver 1 (+1 suspended) · Retailer 0 (1 suspended) |
| Orders by status | Pending 27 · Approved 111 · Packed 37 · Dispatched 70 · Out for Delivery 714 · Delivered 15 · Cancelled 191 |
| Invoices / seller snapshots | 967 / 967 (latest invoice 2026-09-29 06:41 UTC) |
| Payments | 4, all reversed (0 active) |
| Credit notes · refunds · closures · returns · item-level delivery rows | 0 · 0 · 0 · 0 · 0 |
| Delivery events | Arrived 5 · Delivered 3 · Failed 2 |
| Vehicle plans by status | Draft 1 · Planned 3 · Dispatched 6 (latest 2026-09-19) · Completed 1 · Cancelled 2 |
| Active incentive rules | 0 |
| Latest target period end | 2026-08-31 |
| Retailers (not deleted) / with a credit limit > 0 | 1,056 / 0 |
| Active products / without a bag size | 58 / 13 |
| Attendance records / latest date | 151 / 2026-09-29 |

---

## 3. Source code evidence (confirmed, byte-identical to production)

| ID | Evidence | Path | What it shows |
|---|---|---|---|
| **E02** | Route table | `apps/api-php/src/routes.php` | Every API path and the roles allowed; capability switches for closure, returns, re-planning and refunds |
| **E03** | Front controller | `apps/api-php/public_html/index.php` | Request handling, CORS, token check, account status, single-device check, forced password change, role check, error handling |
| **E04** | Authentication | `src/Core/Jwt.php`; `src/Http/Controllers/AuthController.php` (lines 18–19 token lifetimes, 21–140 login, 307 single-device roles, 349 refresh cookie, 394–405 throttling) | HS256 tokens; access token 15 min; refresh token 30 days in `sfa_refresh` HttpOnly cookie; login by e-mail or phone; retailer login requires "allow direct ordering"; default 5 attempts per 15 min |
| **E05** | Row-level scope | `src/Core/Auth.php` `orderScope()` | Sales Executive → own orders; Retailer → own shop; every other role → no row filter |
| **E06** | Order state machine | `src/Domain/OrderStatus.php` | Allowed transitions and which role may request each |
| **E07** | Order rules | `src/Domain/OrderService.php` (create 31–255; transition 275–455; invoice 626–670; outstanding 710) | Minimum quantity, stock availability, price-list override, discount, GST, credit-limit check, rate-request gate on approval, stock deduction and invoice at dispatch, cancellation guards |
| **E08** | Document numbers | `src/Domain/DocumentNumber.php` | `PREFIX/YYYY-YY/00000` per financial year (April–March); locked counter; prefixes SO, INV, CN, VP |
| **E09** | Stock | `src/Domain/Stock.php` (37, 80–95); `ProductController.php` (190–240) | Available = stock − quantity on Pending/Approved/Packed orders; manual adjustment types |
| **E10** | Vehicle plans | `src/Domain/VehiclePlanService.php` (34, 46–100, 654–690, 841–900, 934–1150, 1752–1900) | Plan statuses, eligibility, dispatch, completion, release for re-planning |
| **E11** | Driver portal | `src/Domain/DriverPortalService.php` (72–75 failure reasons, 479–483 action eligibility, 852–1060 whole-order delivery, 1066–1290 item-level delivery, 1440–1460 rejection reasons) | What a driver can record and its effects |
| **E12** | Reconciliation and returns | `src/Domain/DeliveryReconciliationService.php`; `src/Domain/DeliveryReturnService.php`; controllers of the same names | Close remaining quantity; receive rejected return (RESTOCK / WRITTEN_OFF) |
| **E13** | Credit notes | `src/Domain/CreditNoteService.php` (header 1–70) | Only closed quantity is creditable; issued directly; invoice required; tax split from frozen order lines |
| **E14** | Money position per order | `src/Domain/OrderFinancialPosition.php` (header; `settlementStatus()` ~240–252) | Net receivable, money retained, outstanding, refund due; payment-status rule |
| **E15** | Payments | `src/Domain/PaymentService.php` | Methods, reference rule, date rule, collectible limit, reversal-only corrections, idempotency |
| **E16** | Refund register | `src/Domain/RefundService.php`; `RefundController.php`; `routes.php` lines 238–248 | Records external payouts only; correction instead of edit; kill switch |
| **E17** | Credit exposure | `src/Domain/RetailerExposure.php` (header) | Per-order exposure formula used by the credit-limit check and displays |
| **E18** | Incentives and targets | `src/Domain/IncentiveEngine.php` (header); `src/Domain/BagIncentiveAggregator.php`; `bin/ensure-targets.php` | Only Delivered orders earn; rules stack; target rows created by a job that is not scheduled |
| **E19** | Attendance | `src/Http/Controllers/AttendanceController.php` (punch-in 156–260, punch-out 262–330, selfie 590–655); `bin/finalize-attendance.php` | Selfie + GPS punch-in/out; one record per day; nightly INCOMPLETE finalisation |
| **E20** | Beats | `src/Domain/BeatSchedule.php`; `BeatChangeRequestController.php`; `SalesExecutiveController::myBeatToday` | Weekday beat assignment, default beat, change request with admin approval |
| **E21** | Rate change requests | `src/Http/Controllers/RateChangeRequestController.php` | Executive proposes a line rate on a Pending order; admin approves/rejects |
| **E22** | Printable documents | `src/Http/Controllers/DocumentController.php`; `src/Domain/DocumentBuilder.php` (mPDF 8.3.1); `src/Domain/DocumentSellerSnapshot.php` | Bill (purchase order), challan, tax invoice (only after dispatch), credit note; seller details frozen per invoice |
| **E23** | Files | `src/Http/Controllers/UploadController.php`; `AttendanceController::storeSelfie`; `src/Domain/PodEvidenceService.php`; `apps/api-php/docs/POD_BACKUP_RECOVERY.md` | Images ≤ 5 MB validated by content; public `uploads/`; private proof-of-delivery storage |
| **E24** | Field validation | `RetailerController.php` 26–56; `ProductController.php` 24–52, 198–200; `SalesExecutiveController.php` 379–453; `DriverController.php` 46–75; `VehicleController.php` 41–49; `GodownController.php` 36–43; `CompanyController.php` 39–50 | Required fields and limits used in the manual |
| **E25** | Screens and menus | `apps/web/src/App.tsx`; `apps/web/src/components/layout/AppShell.tsx` (38–113) | Every screen, its path, the roles allowed and the menu labels |
| **E26** | Frontend API/session | `apps/web/src/lib/api.ts`; `apps/web/src/store/auth.ts` | Access token kept in memory; silent refresh via cookie; retry on 401 |
| **E27** | Frontend build | `apps/web/package.json`; `apps/web/vite.config.ts`; `apps/web/.env.example` | React 18, Vite 6, TypeScript 5, TanStack Query 5, Zustand 5, React Router 7; `VITE_API_URL` |
| **E28** | PHP libraries | `apps/api-php/composer.json`; `apps/api-php/vendor/` | PhpSpreadsheet (Excel export) and mPDF (PDF) vendored; no framework |
| **E29** | Migrations | `apps/api-php/database/migrations/`; `database/MIGRATIONS.md`; `database/rollbacks/`; `database/schema_migrations.sql` | 27 forward migrations (2026-09-04 → 2026-09-27) + 2 `.ROLLBACK.sql` files + 6 guarded rollbacks in `rollbacks/`; ledger rows 27 in production (E01-k). The base schema that existed before 2026-09-04 has **no migration file** — it exists only in E30 and in backups |
| **E30** | Schema snapshot | `.release-audit/release-packages/prod_schema_structure_2026-09-21.sql` | Structure-only capture (55 tables at that date) used for the table glossary |
| **E31** | Daily backup script | `apps/api-php/scripts/backup_pod.sh`; `apps/api-php/docs/POD_BACKUP_RECOVERY.md`; `apps/api-php/scripts/restore_drill.sh` | What the 21:30 UTC job produces and how to rehearse a restore |
| **E44** | Shared labels | `packages/shared/src/index.ts` | Role labels and order-status labels shown on screen |
| **E45** | Screen labels | `apps/web/src/pages/OrderDetailPage.tsx` (214–248), `VehiclePlanDetailPage.tsx` (325–335), `components/orders/*`, `pages/DriverPlanDetailPage.tsx` | Exact button names used in the manual |

## 4. Historical reports and records

| ID | Document | Path | Date | Used for |
|---|---|---|---|---|
| **E32** | P15 backup package, setup checklist and evidence (incl. `evidence/restore_check_2026-09-29.txt`) | `.release-audit/release-packages/P15_backup_setup/` | 2026-09-27 → 09-29 | Off-site backup design, first restore test **PASS** on 2026-09-29 |
| **E33** | Backup plan | `.release-audit/release-packages/BACKUP_PLAN_2026-09-27.md` | rev. 2026-09-28 | Scope, retention, key-recovery rules; hosting account shared by 8 sites |
| **E34** | Production deployment log | `.release-audit/release-packages/DEPLOYMENT_LOG.md` | 2026-09-24 → 09-28 | Every production change P1–P17 with backups and rollbacks |
| **E35** | Final completion assessment (internal) | `.release-audit/release-packages/FINAL_COMPLETION_ASSESSMENT_2026-09-28.md` | 2026-09-28 | 52-row requirement table; verdict NOT READY; blockers |
| **E36** | Owner QA checklist and handoff (internal; contains retailer names — do not circulate) | `.release-audit/release-packages/OWNER_QA_AND_HANDOFF_2026-09-27.md` | 2026-09-27/28 | Read-only acceptance checks A1–D3, genuine-event checks T1–T6, company-detail fields |
| **E37** | Repository documentation (rewritten for the PHP system) | `docs/ARCHITECTURE.md`, `docs/OPERATIONS.md`, `docs/DEPLOYMENT.md`, `docs/USER-GUIDE.md`, `docs/API-ROUTES.md` | 2026-09-21 | Deployment and operations procedures |
| **E38** | Roadmap (Node-era wording) | `ROADMAP.md` | 2026-08-02 | Phases 1–3 "Done" = original built baseline; Phase 4 = ideas, not commitments |
| **E39** | Developer session notes (memory) | Developer workstation — Claude Code project memory folder, files `sadms-*.md` | 2026-08-23 → 09-29 | Client-verified deployments (e.g. 2026-08-31, 09-01), deploy rules after the 2026-08-23 outage, business-rule reversals |
| **E40** | Test results | this inspection + E34/E35 | 2026-09-28/29 | Frontend **874/874 tests, 71 files — re-run 2026-09-29**; backend 74 files / 1,418 assertions (recorded 2026-09-28, **not re-run** in this inspection) |
| **E41** | Business decision paper: credit notes and payments | `.release-audit/release-packages/BUSINESS_DECISION_credit_note_and_payment.md` | 2026-09-22 | Refund/credit-note policy background |
| **E42** | Recovery matrix | `.release-audit/release-packages/RECOVERY_MATRIX.md` | 2026-09-24 → | Per-release rollback rules |
| **E43** | Legacy balance investigation (internal; names retailers — do not circulate) | `.release-audit/release-packages/SEVEN_BALANCE_RECONCILIATION.md`, `RETAILER_BALANCE_FINDING.md` | 2026-09-22 | Seven pre-SADMS balances awaiting owner decision |
| **E46** | Release packages P1–P17 (manifests, hashes, rollbacks) | `.release-audit/release-packages/P*/` | 2026-09-21 → 09-28 | Per-feature scope and verification |
| **E48** | Private source recovery archive + Git-prepared copy | `~/SADMS_Recovery/2026-09-29/` (outside the project) | 2026-09-29 | Source preservation; see [ACCESS_BACKUP_AND_CONTINUITY.md §7](ACCESS_BACKUP_AND_CONTINUITY.md#7-source-code-preservation-2026-09-29) |
| **E50** | P15 alert delivery tests (written by the parallel backup-setup session) | `.release-audit/release-packages/P15_backup_setup/evidence/alert_tests_2026-09-29.txt` | 2026-09-29 11:37–11:47 UTC | Test A passed with owner-confirmed receipt of Healthchecks down/up and server failure e-mails; Test B pending. **Historical report** — the owner's confirmation is quoted, not independently observed |
| **E55** | P18 production deployment and verification | `DEPLOYMENT_LOG.md` (P18 entry); `P18_handover_safeguards/evidence/production_verification_2026-09-29.md`, `production_swap_log_2026-09-29.txt` | 2026-09-29 13:20Z–14:49Z | Owner-run authenticated check 23/23 (reported by owner); error log quiet |
| **E53** | P19 proposal — no cancellation after dispatch/invoice for any role; closed-shortfall example measured | `.release-audit/release-packages/P19_PROPOSAL_admin_cancel_boundary/` | 2026-09-29 | Not applied to the working tree; 14/14 |
| **E54** | P18 release-readiness evidence | `P18_handover_safeguards/evidence/` (`rehearsal_php82_mariadb118.txt`, `staged_swap_intermediate_states.txt`, `post_deploy_check_on_synthetic_data.txt`); server opcache settings read 2026-09-29 (CLI: enabled, validate_timestamps=1, revalidate_freq=2) | 2026-09-29 | 72/72 on the production software versions; every swap state safe |
| **E51** | P18 local fixes and regression tests | `.release-audit/release-packages/P18_handover_safeguards/` (MANIFEST, baseline, files, patches, tests, evidence) | 2026-09-29 | Fixed locally, not deployed; test results in the manifest |
| **E52** | Restricted reconciliation of cancelled invoiced orders | Kept **outside the project and Git** on the developer's computer (restricted folder); only aggregates are quoted in these documents | 2026-09-29 | 168 orders, overlap with the 11 executive cancellations, stock/payments/credit-note/trip status |
| **E49** | Isolated verification of OBS-1/2/10 | [`evidence/OBS_VERIFICATION_2026-09-29/`](evidence/OBS_VERIFICATION_2026-09-29/) | 2026-09-29 | 35/35 backend checks via real login + front controller on a local synthetic database; frontend 2/2 |
| **E47** | Integrated source baseline | `.release-audit/release-packages/INTEGRATED_SOURCE_BASELINE.md` | 2026-09-24/26 | Which copies of shared files are current; never redeploy superseded copies |

## 5. Observations made while preparing this handover (new; not previously reported)

These come from reading the code during this inspection. None was tested against production and none has been fixed. They are listed so the incoming developer can verify them.

| ID | Observation | Basis | Status |
|---|---|---|---|
| **OBS-1** | A signed-in **Driver** can call several shared read endpoints (`GET /orders`, `GET /orders/{id}`, order invoice/bill/challan PDFs, `GET /orders/{id}/payments`, `GET /reports/sales`) and is **not row-filtered**, because `Auth::orderScope()` applies no filter to roles other than Sales Executive and Retailer. The driver's menu does not show these screens, but the API would answer. | E02 (routes marked `'*'`), E05, `Domain/OrderFilter.php` lines 100–105 | **CONFIRMED 2026-09-29** by isolated test (E49, checks 1.1–1.8). See [CODE_FINDINGS_VERIFICATION.md](CODE_FINDINGS_VERIFICATION.md#obs-1--driver-access-to-unrelated-business-data). |
| **OBS-2** | Manually moving an order to **Delivered** from Order details after an **item-level (partial) delivery** was recorded would run the whole-order crediting step again (target achievement and the legacy `outstanding_amount` column), because the manual path does not skip it. Item-level deliveries have never been recorded on production (0 rows, E01-k). | E07 lines 336–345, E11 lines 1246–1262, `OrderController::transition` | **CONFIRMED 2026-09-29** by isolated test (E49, checks 2.1–2.8); not occurred on production (0 item-level rows). See [CODE_FINDINGS_VERIFICATION.md](CODE_FINDINGS_VERIFICATION.md#obs-2--partial-delivery-followed-by-manual-delivered). |
| **OBS-3** | Order **Reject** exists on the server (Pending → Rejected) but no screen offers it; the pending-order queue endpoint is also not used by any screen. | E06, E25, `OrderDetailPage.tsx` 198–201 | Confirmed (code). Use **Cancel** with a reason. |
| **OBS-4** | Placing an order has **no duplicate-submission key** (payments, refunds, credit notes, closures, returns and driver actions all have one). | `grep` of idempotency usage; E07 | Confirmed (code). Screen disables the button while saving (not verified in a browser). |
| **OBS-5** | Files in `public_html/uploads` (product images, retailer shop photos, **attendance selfies**) are served to anyone who has the exact link; names are random and listing is blocked (403). | E01-f, E01-g, E23 | Confirmed (production config). Privacy decision for the client. |
| **OBS-6** | `README.md` (project root) still says remaining work is "not yet deployed" — outdated; the deployment log shows P1–P17 live. `ROADMAP.md` describes the earlier Node design. | E34, E37, E38 | Confirmed. Documentation debt. |
| **OBS-7** | Many backup copies of source files sit beside live source (`apps/web/src/pages/*.bak*`, `*.backup`, `*.before_*`) and dozens of dated backup folders sit in the server's `domains/sadms.shop/` folder. | directory listings | Confirmed. Clean-up needs care: some are rollback points recorded in E34. |
| **OBS-8** | 60 tables exist in production; the table glossary (Technical guide §6) lists 61 names compiled from the 2026-09-21 capture plus later migrations. One name in that compiled list is therefore not present (or was renamed). | E01-k, E29, E30 | Needs a `SHOW TABLES` reconciliation by the developer. |
| **OBS-9** | Six vehicle plans have been in **Dispatched** since 2026-09-19 and 70 orders sit in **Dispatched**; 714 orders sit in **Out for Delivery** while only 15 are **Delivered**. Most were moved by hand, not through vehicle plans. | E01-k, E35 §3.8 | Confirmed (data). Operational practice, affects incentives and reports. |
| **OBS-10** | Order details shows the forward status buttons (e.g. **Approved**, **Packed**) to Sales Executives and Retailers because `allowedTransitions` is not filtered by role; the server then refuses with 403. Separately, Sales Executives and Retailers are permitted to **cancel** their own orders at **any** status before Delivered, including Dispatched and Out for Delivery (stock is then restored). | `OrderController.php` line 152; `OrderStatus::PERMITTED_BY_ROLE`; `OrderDetailPage.tsx` 198–248 | **CONFIRMED 2026-09-29** by isolated test (E49, checks 10.1–10.4) and a frontend test; **occurred on production**: 11 orders cancelled after dispatch by Sales Executives (E01-n). See [CODE_FINDINGS_VERIFICATION.md](CODE_FINDINGS_VERIFICATION.md#obs-10--cancellation-by-executivesretailers-and-refused-actions-shown-on-screen). |
| **OBS-11** | Test and legacy files in the working tree contain real personal data: a staff member's name and company e-mail (4 files); an **active Sales Executive's phone number**, including 9-digit and +91-prefixed variants (`test_phone_validation.php`, `ResourceForm.test.tsx`); the **active Super Admin's phone** and two numbers of deleted records (retired Node seed/reset/test files, legacy docs). `apps/web/src/pages/LoginPage.tsx` (live source) uses a placeholder number that matches a **deleted** production record | code search; server-side fingerprint comparison with production phone fields (2026-09-30; no numbers transferred) | **Confirmed.** Replaced with synthetic values in the **Git-ready copy** (tests pass); `LoginPage.tsx`: placeholder replaced in the working source and Git-ready copy on 2026-09-30 (**undeployed**; live site unchanged). The r3 archive still contains the +91 variant and the numbers in `ResourceForm.test.tsx`/legacy files (r3 kept unchanged by instruction); working tree unchanged |
