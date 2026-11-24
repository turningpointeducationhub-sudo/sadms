# P25 — Access control: retailer credit terms (S1) and retailer portal sessions (S3)

**Status: PREPARED AND TESTED LOCALLY — NOT DEPLOYED, NOT APPROVED.** Prepared 2026-10-12. Scope: **sadms.shop only.**
Deploy only on the owner's explicit approval. Independent of P26 (no shared file); either may go first. Since the 2026-10-12 review, steps 1 and 6 accept P26's
files when they are exactly P26's packaged form, all together (`backend/COMPANION_DEPLOYED_SRC.sha256`). Both orders were
rehearsed, with rollbacks in either order (§R).

| Layer | Change |
|---|---|
| Backend | 3 files (`backend/DEPLOY_FILES.sha256`): `src/Http/Controllers/RetailerController.php`, `src/Http/Controllers/AuthController.php`, `public_html/index.php` |
| Frontend | none |
| Database | no migration, no data change |

Baseline: production after P24 — `src/` = `backend/EXPECTED_PRODUCTION_SRC.sha256` (97 files, the P24-verified live set);
`public_html/index.php` = `3723188058dda596…` (read-only live copy of 2026-09-30; no release has touched it since).
Built in `.release-audit/work/P25_access_control/tree` (copy of the P24 tree). The main `~/Downloads/sfa-oms` tree was
not modified. Nothing in production was accessed while preparing this package.

## 1. Findings, reproduced on the deployed code

Harness `tests_not_deployed/repro_findings.php` drives the real API (P24 tree, local) on fictional data. Baseline
result `evidence/baseline_P24.log`; the checks state the **correct** behaviour, so FAIL = defect reproduced.

| | Reproduced on P24 | Cause |
|---|---|---|
| **S1** | An executive's `PATCH /retailers/{own shop}` with `creditLimit 99999, creditDays 90` → **200**, stored. Also accepted: `paymentTerms`, `allowDirectOrdering` (portal on/off), and a **create** carrying a credit limit (201). | `RetailerController` only strips `salesExecutiveId` for non-admins; the form merely hides the other fields. |
| **S3** | Portal switched off while the retailer was signed in: next request **200**, refresh token still mints access (**200**), re-enabling revived the old session; a deleted shop's login kept working (200/200). New sign-ins were already refused (403). | The portal switch was checked at sign-in only; the per-request check (`index.php`) and `refresh()` look at account status alone. |

## 2. Fix (smallest local change)

**S1 — `RetailerController::assertTermsUnchangedByExecutive()`**, called on create and edit before anything is saved.
A non-admin request that would **change** `creditLimit`, `creditDays`, `paymentTerms`, `priceListId` or
`allowDirectOrdering` is refused **403** "Only the office can set a shop's credit limit, credit days, payment terms,
price list or portal login." — the whole request, so nothing half-saves. A value equal to the stored one (on create:
the form default 0 / 0 / empty / off) is not a change and passes, so a client echoing unchanged values keeps working.
`portalPassword` is only used together with `allowDirectOrdering`, so it is covered.

**S3 — follow the existing session architecture.** RETAILER is already a single-device role: `index.php` refuses any
access token whose session row is revoked, on every request.
* `RetailerController::update()` — switching the portal **off** revokes every live `refresh_tokens` row of that login,
  in the same transaction as the change; `destroy()` does the same for a deleted shop.
* `AuthController::retailerPortalOpen()` — the rule sign-in already applied (shop exists and portal on), now also
  checked by `index.php` on every request and by `refresh()`. This covers a flag changed outside the screen and makes
  the switch authoritative. Response **401** "Online ordering is not enabled for your account." — the app's existing
  401 handling signs the retailer out.

## 3. Affected permissions

| Role | Before | After |
|---|---|---|
| Sales Executive | could set credit limit/days, payment terms, price list, portal login on own shops via API (create and edit) | refused (403) unless the value is unchanged; every other own-shop edit unchanged; still cannot reassign or touch other executives' shops |
| Super Admin | unchanged | unchanged |
| Retailer | kept access up to 30 days after portal-off or shop deletion | refused on the next request and on refresh; new sign-in refused (unchanged); re-enabling needs a fresh sign-in |
| Driver | — | unaffected |

No stock, invoice, payment, balance, exposure, target or incentive effect.

## 4. Tests

| | Result | Evidence |
|---|---|---|
| New suite `test_retailer_terms_and_portal_access.php` (real HTTP, own DB) | **30/30** on P25; **18 FAIL** on unmodified P24 | `evidence/new_tests_against_baseline_P24.log` |
| Harness S1 + S3 (21 checks) | P24: **10 FAIL** (S1 5, S3 5 — the defects); P25: **21/21** | `evidence/baseline_P24.log`, `evidence/candidate_P25.log` |
| Full backend suite (PHP 8.2, MariaDB 11.8 container) | **80/81 files**, per-file counts identical to the P24 record + the new suite | `evidence/backend_full_P25.log` |
| — the 1 failing file | `test_ca_sales_export.php`: identical on P24, P25, P26 (**42 passed, 1 failed** — the warning that belongs to the undeployed GST package). In the full run it stopped early on leftover rows (its bootstrap resets port 3306 only); re-run on a clean DB | `evidence/ca_export_test_clean_db_comparison.log` |
| P25 + P26 together (combined tree) | harness **51/51**; full suite **81/82**, identical to the P24 record plus both new suites (same single CA-export assertion) | `evidence/combined_P25_P26.log`, `evidence/backend_full_combined_P25_P26.log` |
 Deployment rehearsal (simulated server: PHP 8.2.33 image, production layout + recorded P24 files, 30-row ledger) | preflight ALL PASS; backup; install (3 files, dependency order); server check ALL PASS (front controller answers 401); second install refused; rollback restored the baseline (preflight ALL PASS again); redeploy ALL PASS | `evidence/rehearsal_P25.log` |

Adjacent behaviour verified: executive create with defaults, legitimate edits, other executive's shop (404),
reassignment ignored, Super Admin setting terms, executive/admin/driver sessions untouched, portal-off on a shop
without a login, re-enable then fresh sign-in.

## 5. Deployment (owner approval required)

Upload this folder to `~/release_staging/`, then on the server:

1. `bash tools/1_preflight_readonly.sh` — all PASS (also prints how many retailer logins will be signed out, and an INFO line
   saying whether P26 is installed).
2. `bash tools/2_backup_before_release.sh` → note the backup directory.
3. *(no step 3: no migration)*
4. `bash tools/4_install_backend.sh` — AuthController, RetailerController, then index.php (it calls the new method).
5. *(no step 5: no frontend)*
6. `bash tools/6_post_deploy_server_check.sh <backup dir>` — all PASS.
7. Owner checks: as Super Admin edit a shop's credit limit (works); as an executive, edit an own shop's name (works).

## 6. Rollback and its limits

`bash tools/9_rollback.sh <backup dir>` restores the three files (index.php first). No database change to undo.
**Limits:** sessions ended while P25 was live stay ended (affected retailers sign in again if their portal is on);
credit terms the office set in the meantime are kept. P25 does **not** review or reset terms executives set before
it — see `../FINDINGS_HISTORICAL_IMPACT_PLAN_2026-10-12/` (read-only plan, not run).

## 7. Business decisions

* None blocks this package. It enforces what the screen already shows (fields hidden from executives). If the owner
  wants executives to set credit terms, that is a deliberate change of rule (previously listed as D-04) and this
  package should not be deployed.
* `priceListId` and `paymentTerms` are included because no executive screen offers them; price lists are not usable
  today (no screen), so this has no visible effect.

## R. Review 2026-10-12 (scope unchanged; deployed files unchanged)

* **Rules confirmed:** credit limit, credit days, payment terms, price list and portal access (`allowDirectOrdering`) are
  admin-controlled; an executive's change of any of them is refused (403), unchanged values pass.
* **Re-enable does not revive old tokens:** `evidence/review_supplement_P25.log` (8/8). Portal off → on, then, **before any
  fresh sign-in**, the old access token gets 401 and the old refresh token gets 401 (no access minted). A fresh authorised
  sign-in then works, and its refresh works. On P24 the two old-token checks fail; the old refresh returns 200
  (`evidence/review_supplement_P25_on_P24_baseline.log`).
* **Gap found and fixed (tooling only):** steps 1 and 6 compared the whole live `src/` with P24. Whichever of P25/P26 went
  second would have stopped at its preflight. They now accept the companion package's files only in exactly its packaged
  form and only all together. A half-installed or altered companion still FAILs. `evidence/rehearsal_combined_P25_P26.log`
  covers P25→P26 and P26→P25, server checks of both, each rollback leaving the other intact (both rollback orders), and
  the two refusal cases. Install (step 4) and rollback (step 9) touch only this package's three files; they were not
  changed.
* **Live-baseline requirements:** `src/` = P24's 97 files, except P26's five files in exactly P26's packaged form.
  `RetailerController.php` 2da92862…, `AuthController.php` d08992f6…, `public_html/index.php` 37231880… (last read live
  2026-09-30; P26 does not touch it). PHP 8.2; ledger 30 rows.

## A. Approval wording (owner)

> **I approve deployment of P25_ACCESS_CONTROL_S1_S3_2026-10-12 to sadms.shop: the three backend files RetailerController.php (16f6f73f), AuthController.php (ad154db4) and public_html/index.php (52bb17d4). Only Super Admin may set or change a retailer's credit limit, credit days, payment terms, price list or portal access. Switching a retailer's portal off, or deleting the retailer, ends that login's existing sessions. Backup first, follow the package steps in order, stop and roll back on any failed check. Do not change coupgrade.com.**
