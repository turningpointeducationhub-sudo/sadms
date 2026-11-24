# P29a — Shop selector: every retailer selectable + unapplied-filter notice

**Status: PACKAGED, NOT DEPLOYED. Requires the owner's exact approval (§A). Requires the deployed P28d + P29 (§1).**
Owner request 2026-10-23: the Shop-wise Order Report's shop selector showed only a few retailers; make every authorised
retailer selectable and make unapplied filter changes visible. Still a single-shop report. coupgrade.com and the CRM are out
of scope.

## 1. Required baseline — the deployed P28d + P29 (and nothing else)

| Item | Required live value |
|---|---|
| `src/` | the 104 PHP files of `P29_SHOP_ORDER_REPORT_2026-10-23/backend/EXPECTED_SRC_AFTER_P29.sha256` (here `backend/EXPECTED_PRODUCTION_SRC.sha256`) |
| `src/Domain/ShopOrderReportService.php` | P29 `99783de9225a880e3576c80d5b073c9a8f6573a2fceeeddd7885735a91c16ddd` (replaced) |
| `src/Http/Controllers/ShopOrderReportController.php` | P29 `7b55a36f67d42b62cfb46eea2008a62a95e13328d6c30cfe6cdccabdca854e73` (replaced) |
| `src/routes.php` | P29 `05dd55a220d8fd9131d2c8bc98a00de50bc014cfdca79be9be86c3c1f9f18b81` — **NOT changed by P29a** (checked before, during and after) |
| `public_html/index.html` | P29 `97b00049dde9889f55399d9d0fd719554043b92f833af3fb090306096f6ff12e` |
| `public_html/index.php` | P25 `52bb17d4…` (not touched) |
| Database | migration ledger 33 (M14); P29a adds **no** migration and never writes |

`tools/1_preflight_readonly.sh` checks all of this freshly and stops otherwise (then: no backup, no rollback).

## 2. Contents (only these change)

| Part | What | sha256 |
|---|---|---|
| `src/Domain/ShopOrderReportService.php` | P29 file **+44 lines, none removed**: new `shopsPage()` — every shop of the company (active, inactive, deleted — labelled), alphabetical (name, code, id), pages ≤ 100 with total; search by name/code/owner over the whole company; Super Admin + tenant; ignores report filters. Report calculations and exports untouched | `be7a88257508880648135cc128b97ed8d01d549b06936a647d8419634c4fc145` |
| `src/Http/Controllers/ShopOrderReportController.php` | P29 file **+11 lines, none removed**: `GET /reports/shop-orders/shops?page=&perPage=&search=` → that page; without `page` the P29 contract is unchanged (array ≤ 20, `?shopId=` lookup) | `e6da03e7bf4fe8f1b7b2379f313b2062c55ff61a1e201a36c666b7f40f86ffe2` |
| Frontend | build **`index.html` 18aa535341282d0d54fcdbdb92cf43dc3e6666a329dfe78e5fc8c231349b1474**, 83 files, 64 new assets (shared chunk names change), 0 clashes; only `ShopOrderReportPage.tsx` changed (`frontend/src_patches/`) | `frontend/UPLOAD_FILES.sha256` |
| `routes.php`, migration, dependency, data | **none** | — |

Selector: pages of 50, "Showing X of Y retailers", Load more + load on scroll + keyboard, server search over all shops,
name + code + owner, Inactive/Deleted labels, selected shop kept and pinned, phone-friendly (closes only on outside tap /
Escape / choice; 44 px+ rows). Pending-filter notice: when the controls differ from the applied report, an amber notice names
the shop, period and status the report, downloads and print still use; the Apply button is highlighted.

## 3. Install compatibility (rehearsed)

Service first, then controller, then frontend. Every intermediate state works: P29 controller + P29a service (the service only
gained a method); P29a backend + P29 frontend (the P29 contract — array / `?shopId=` — is unchanged, so the live P29 page keeps
working until `index.html` switches); full P29a. `routes.php` never changes, so no route appears or disappears.

## 4. Deployment (owner approval §A first) — on the server, from the staged package

```
cd ~/release_staging/P29A_SHOP_SELECTOR_ALL_RETAILERS_2026-10-23
bash tools/1_preflight_readonly.sh                 # PREFLIGHT: ALL PASS — fresh, read-only. FAIL → stop (no backup, no rollback)
BK=$(bash tools/2_backup_before_release.sh)        # verified backup (BACKUP_SHA256SUMS) — prints the backup dir
bash tools/3_install_backend.sh                    # service, then controller; routes.php checked unchanged; all 4 report
                                                   #   routes 401 in 5 consecutive rounds, 2 s apart, ≤ 180 s (else exit 6)
bash tools/4_install_frontend.sh                   # new assets, index.html last
bash tools/5_post_deploy_server_check.sh "$BK"     # SERVER CHECK: ALL PASS — run once, never re-run to obtain a pass
```

Upload: `COPYFILE_DISABLE=1 tar | ssh sadms-hostinger` (umask 077), compare the archive sha256, `sha256sum -c SHA256SUMS`.
Exclusive production access agreed with the P28d session first. Every installed file mode 644 (set by the tools).
Step 5 also runs the **installed selector code server-side, read-only** (PHP CLI, READ ONLY transaction): for every company it
pages through all shops and requires total, ids and order = an authoritative SQL list — signed-out HTTP checks alone cannot
see code behind sign-in. Then the owner's signed-in checks: `POST_DEPLOY_CHECKLIST.md`.

## 5. Rollback — `tools/9_rollback.sh <backup dir>` → exactly the deployed P29

* **Preflight fails → STOP**: nothing changed; no backup, no rollback.
* **A step fails after changes began →** `bash tools/9_rollback.sh "$BK" --check` (read-only), then `bash tools/9_rollback.sh "$BK"`
  only if the check passes. The guard refuses (exit 7, nothing changed) if a release backup newer than this one exists, a live
  `src/` file is neither the P29 nor the P29a version, a P29 file is missing, `routes.php` is not 05dd55a2, or the live
  `index.html` is neither P29's nor P29a's. Never force a refused rollback. A partial P29a install is accepted.
* The rollback restores P29 `index.html`, then the P29 controller, then the P29 service; requires `src/` = the 104 P29 files;
  waits for the report routes to answer 401 in 3 consecutive rounds (P29 stays live). It then **moves its backup** to
  `~/sadms_release_backups/rolled_back/` (kept intact) so that P29's own guarded rollback is not blocked by a rolled-back
  P29a backup.
* **Order once P29a is live: P29a's rollback → P29's → P28d's.** P29's rollback refuses while P29a files are installed.
  P29's step-5 check reports differences while P29a is installed (the two files, the src list, index.html); after a P29a
  rollback P29's step 5 is ALL PASS again (rehearsed).

## 6. Verification (evidence in `evidence/`)

| Check | Result | Evidence |
|---|---|---|
| Cause | selector API `LIMIT 20` (no page, no total); production (read-only count 2026-10-23 03:51Z): 1,280 retailers (1,273 active, 2 inactive, 5 deleted), 148 shared names, 369 without orders → selector showed 20 of 1,280. "Approved" vs Out-for-Delivery = unapplied draft filter (downloads already used applied filters) | `WORK_README.md` |
| Backend suite | **29/29** on PHP 8.5.9 and **29/29** on PHP 8.2.33 (23 P29 checks + 6 selector checks + HTTP) | `test_shop_order_report_php85.log`, `…_php82.log` |
| Frontend | `tsc` clean; vitest **1032/1032** (93 files) | `frontend_vitest_P29a.log` |
| Preview (1,281 fictional shops) | API pages = 1,281 distinct ids identical to SQL alphabetical order; "Showing 50 of 1,281 retailers"; Load more / scroll; search finds last shop, mid-list owner, 10 same-name shops by code; pending notice; phone rows 52 px | `tests_not_deployed/preview/screenshots/` |
| Rehearsal | P28d → P29 → P29a with each package's own tools; compatibility states; CDN imitation; delayed / intermittent / permanent route failure; guard refusals; rollback = exact P29; P29's own step 5 ALL PASS after rollback; P29 rollback check passes afterwards | `rehearsal_P29a.log` |

## A. Approval wording (the owner copies this exactly to authorise production)

> **I approve deployment of P29A_SHOP_SELECTOR_ALL_RETAILERS_2026-10-23 to sadms.shop on top of the deployed P28d + P29 state (src/ 104 files with routes.php 05dd55a220d8fd9131d2c8bc98a00de50bc014cfdca79be9be86c3c1f9f18b81, ledger 33, frontend index.html 97b00049dde9889f55399d9d0fd719554043b92f833af3fb090306096f6ff12e), consisting of: the backend files (sha256, service first) src/Domain/ShopOrderReportService.php be7a88257508880648135cc128b97ed8d01d549b06936a647d8419634c4fc145 (replacing 99783de9225a880e3576c80d5b073c9a8f6573a2fceeeddd7885735a91c16ddd); src/Http/Controllers/ShopOrderReportController.php e6da03e7bf4fe8f1b7b2379f313b2062c55ff61a1e201a36c666b7f40f86ffe2 (replacing 7b55a36f67d42b62cfb46eea2008a62a95e13328d6c30cfe6cdccabdca854e73); with routes.php unchanged; and the frontend build index.html sha256 18aa535341282d0d54fcdbdb92cf43dc3e6666a329dfe78e5fc8c231349b1474 — the Shop-wise Order Report's shop selector listing every retailer of the company (alphabetical, paged, searchable by name, code or owner, inactive and deleted labelled) and a notice for unapplied filter changes, Super Admin only, with no migration, no new dependency and no change to report calculations, exports, orders, stock, invoices, payments, credit notes, returns, CA/Tally exports or P28d. Step 1 must confirm, read-only and fresh, the deployed P28d + P29 state; if it fails, stop without backup or rollback. Step 2 must complete and verify the backup; every installed file must be mode 644; step 5 must pass in full on its single run. If a step fails after changes began, run tools/9_rollback.sh --check first and roll back only if it passes; never force a refused rollback. Do not change coupgrade.com or the CRM.**
