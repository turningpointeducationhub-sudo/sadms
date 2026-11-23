# P28b1 — Trip Stock Reconciliation: product status wording (frontend only)

**Status: PACKAGED, NOT DEPLOYED, NOT APPROVED.** Prepared 2026-10-19. Scope: **sadms.shop frontend only** — no backend
file, no migration, no database write, no tool of P28b changed. coupgrade.com and the CRM are out of scope.
Baseline: the deployed P28b (`P28B_TRIP_RETURNS_RECEIPTS_2026-10-14`, deployed 2026-10-18): `index.html` **33272093…**,
`src/` = P28b's 99 files (`backend/EXPECTED_SRC_P28B.sha256`). Step 1 compares both freshly and refuses on any difference.

| Layer | Change |
|---|---|
| Frontend | 1 source file (`frontend/src_patches/TripStockReconciliationSection.tsx.diff`) → build `index.html` **173bf5e7…** (`VITE_API_URL=https://sadms.shop/api/v1`), 81 files, **63 new assets** (`frontend/NEW_ASSETS.txt`), 17 already live and identical, **0 clashes**; source maps kept out of `dist/` |
| Backend / database | **none** (verified unchanged before and after by the tools) |
| Tools | 1 preflight (read-only) · 2 backup · 3 install frontend · 4 server check (read-only, incl. HTTP) · 9 frontend-only rollback |

## Why
Owner's live view-only check 2026-10-19: VP/2026-27/00018 (still out) — Record Receipt correctly lists BHAGAR 2 KG and
Khobara anjeer 3 KG as not back, but the product rows showed a green **"Accounted"**. The badge counted "outstanding"
lines, which the server computes only once a plan is COMPLETED; on a trip still out nothing was outstanding, so the badge
fell through to "Accounted". Display only — it never meant goods were physically returned; quantities and records are
right. Reproduced on fictional data (`tests_not_deployed/preview/screenshots/00_BEFORE_…png`).

## What changes (screen and print)
* **Product row badge** = the state of its least settled order line, in the line rows' words: Inconsistent › Not
  attempted › **Awaiting return** › **Trip in progress** › **Resolved** › **Delivered** › Order cancelled; "· N lines" when
  several lines share an open state. Desktop row and phone card.
* **"Accounted" → "Resolved"** (line and product); trip header **"All quantities accounted" → "All return quantities
  resolved"**. Tooltip on every Resolved badge, and a note in the print header:
  > Resolved: return quantities are accounted for — every not-accepted or never-attempted quantity has a record
  > (restocked, damaged (held) or written off). Damaged (held) goods may still await a separate decision. This is not a
  > reconciliation sign-off.
* **Visible on phones too** (no hover there): a Resolved product row that includes damaged (held) goods shows
  "Includes damaged (held) — awaiting a separate decision" under the badge.
* Unchanged: quantities, columns, Record Receipt, the order screens, the print signature lines.

### Known wording difference — Excel (backend, not changed in this release)
| State | Screen and print (P28b1) | Reconciliation Excel (P28b backend, unchanged) |
|---|---|---|
| ACCOUNTED | Resolved | Accounted (returned / written off) |
| ON_VEHICLE | Trip in progress | On vehicle / trip not completed |
| NOT_ATTEMPTED | Not attempted | Not attempted — no return record |
| Trip ALL_ACCOUNTED | All return quantities resolved | (no trip status in the workbook) |
Aligning the Excel text needs a backend change (`TripStockReconciliationController::stateLabel`) and its own review.

## Tests and evidence
| | Result | Evidence |
|---|---|---|
| Frontend | `tsc` clean; vitest **971/971** (86 files): 5 new — trip still out with pending goods → "Awaiting return", never Accounted/Resolved; least-settled-line rule incl. "· 2 lines"; Resolved vs Delivered; Resolved tooltip/print note wording (accounted for, damaged-held may await a decision, no sign-off), visible damaged-held note, print uses the same words and never "Accounted"; 2 existing counts updated (the product row repeats its line's word) | `evidence/frontend_vitest.log`, `tests_not_deployed/frontend/*.diff` |
| Build | production configuration; package build = tested candidate 173bf5e7… | `evidence/frontend_build_*` |
| Previews (fictional data, view only) | desktop + phone: Awaiting return and Trip in progress (trip still out), Resolved with damaged held and Delivered (completed trip); print view; before (deployed P28b) for comparison | `tests_not_deployed/preview/screenshots/` |
| **Rehearsal** (PHP 8.2.33; deployed P28b layout: P28b src, P27+P28a+P28b public_html; DB = clone of the fictional preview with real P28b records: 2 returns incl. 1 damaged held, 1 expected-back row, ledger 31, control ACTIVE/DISABLED; staged copy owner-only) | install without backup refused; preflight ALL PASS; backup verifies; install 63 added / 17 identical, index last; server check ALL PASS incl. **81/81 files mode 644**, nothing removed or changed, backend/M12/control/records unchanged, **HTTP: / and 65 entry/new files 200 with the package's bytes**, API 401; check FAILS on an unreadable asset and on a changed backend file; **frontend-only rollback**: index 33272093 back, HTTP 200, src/M12/ledger/control/log unchanged, records 2/1 intact, receipts route 401, P28b status ACTIVE/DISABLED; second run idempotent; refuses with an unknown index; redeploy ALL PASS | `evidence/rehearsal_P28b1.log`, `tests_not_deployed/local_tools/rehearse_P28b1.sh` |

## Deployment (owner approval required)
Upload this folder to `~/release_staging/`, then on the server, in order (stop on any failure):
1. `bash tools/1_preflight_readonly.sh` — ALL PASS (live = P28b: index 33272093, src 99 files, M12, control row).
2. `bash tools/2_backup_before_release.sh` → note the backup directory (index.html, hash lists, read-only P28b DB snapshot; BACKUP_SHA256SUMS verified).
3. `bash tools/3_install_frontend.sh <backup dir>` — new assets first, `index.html` last, every file mode 644.
4. `bash tools/4_post_deploy_server_check.sh <backup dir>` — ALL PASS, including web-readable files and the HTTP checks.
5. Owner look-only checks: `POST_DEPLOY_CHECKLIST.md`.

## Rollback (frontend only)
`bash tools/9_rollback_frontend.sh <backup dir>` restores P28b's `index.html` (33272093…) and verifies it over HTTP.
It changes no `src/` file, no migration, no database record and no P28b tool or setting; P28b's recovery mode,
cancellation guard and receipt safeguards stay as they are. P28b1's new assets stay on disk unreferenced.

## Still pending (unchanged by this release)
Genuine receipt posting and the stock-effect check (P28b checklist item 8): only when a real physical return happens —
no production transaction is made for testing. The order-entry precision issue (separate note) is not part of this.

## A. Approval wording (owner)
> **I approve deployment of P28B1_TRIP_PRODUCT_STATUS_LABEL_2026-10-19 to sadms.shop: a frontend-only change replacing the deployed P28b build index.html 33272093 with index.html 173bf5e7 (63 new assets, no clashes). It changes only the Trip Stock Reconciliation wording: product rows take the status of their least settled line ("Awaiting return", "Trip in progress", "Resolved", "Delivered"), "Accounted" becomes "Resolved" with the note that return quantities are accounted for, damaged (held) goods may still await a separate decision and this is not a reconciliation sign-off; the Excel wording stays unchanged as a known difference. No backend file, migration, database record or P28b tool or setting changes. Step 1 must confirm, read-only and fresh, that production is the deployed P28b state; step 2 must complete and verify the backup; every installed file is set to mode 644 and step 4 must confirm web readability and HTTP 200 with the package's bytes for the page and its files. If anything fails, stop and roll back with tools/9_rollback_frontend.sh, which restores only index.html 33272093 and leaves P28b's backend, migration, records and safeguards untouched. Do not change coupgrade.com.**
