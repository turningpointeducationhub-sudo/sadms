# P30 — SADMS's own English / हिंदी / मराठी for the Sales Executive workflow (includes P31's New Order footer)

**Status: READY FOR OWNER REVIEW AND APPROVAL — NOT DEPLOYED.** Final combined build `index.html`
**34b59bd76387c59aa2914aa2053989b698574f30865e08e1ea91df9c34a31f11** (2026-10-26), built on the deployed P32 source with
**P31 included** (owner decision 2026-10-25), the owner-supplied wording corrections applied, and the New retailer form kept on
screen at enlarged text (owner-authorised 2026-10-25, §2). Every earlier P30 hash (b775114c, 49a4d8d6, 29b0f660, f3f95278,
99dd4989, 030c01f3, **6f9681e5** with its SHA256SUMS 64265c39) is superseded and must not be used. The standalone P31 package
is withdrawn ("WITHDRAWN — DO NOT DEPLOY" in its DEPLOYMENT_LOG, codex-crm-cc).
Requires the deployed P32 (on P29b). Frontend only — no backend file, no migration, no data change.

## 0. Why

SADMS had no interface language of its own; a Hindi/Marathi phone saw it in Hindi only through the browser's page
translation. In a browser emulation with a translation MODEL (P29b `evidence/LANGUAGE_REPRO_MATRIX.txt`), that translation
crashed screens mid-save, hid validation messages, and left the app English after a reload. On Demo Exec's own phone Chrome
translation remains a **hypothesis** until verified there. P30 gives SADMS its own Hindi and Marathi for the field workflow,
so translation is not needed.

## 1. Required baseline — the deployed P32 (P28d + P29 + P29a + P29b + P32)

| Item | Required live value |
|---|---|
| `public_html/index.html` | P32 `781610b61b13cc4dfe7e5b34474999e283eee986853dd9e8d1996c499de598ff` |
| `src/` | the 104 files of `backend/EXPECTED_LIVE_SRC.sha256` (= P32's `EXPECTED_SRC_AFTER_P32.sha256`) — **not changed by P30** |
| migration ledger | 34 (P30 adds none) |

Read-only production check 2026-10-25 14:52:20Z (all-clear from codex-crm-22, -97, -f8, -cc): index `781610b6…`, all 104 src
files as expected, routes `05dd55a2`, ledger 34. If the live baseline differs before deployment, step 1 stops and P30 is
reconciled with it first.

## 2. What changes (84 files uploaded, 66 new assets; source changes in `frontend/src_patches/` against the P32 tree, incl. `index.html.diff`)

* **P32's Today's Bookings cards are kept exactly**: every todayBookings / BookingCard / bookedOn / bookedBy line of
  `DashboardPage.tsx` is identical to P32's, `OrdersPage.tsx` is byte-identical; admin-only, in English.
* **P31 — New Order "+ Create New Retailer" footer (included).** In the shop selector the button is a fixed footer inside the
  bordered box, outside the scrolling list, visible while loading, searching, with no match and after clearing; a new search
  term starts the list from the top (the page does not move). Label = P30's translated `order.createRetailer` (नई दुकान जोड़ें /
  नवीन दुकान जोडा); same `setRetailerCreateOpen` and New retailer dialog; no permission change; P30's form drafts and
  submission-key protection unchanged. Port of codex-crm-cc's tested diff 8e20b771 (result `NewOrderPage.tsx` 2b6a3aad,
  reviewed by codex-crm-cc as a faithful port; `evidence/P31_merge_NewOrderPage.diff`) + their test
  `P31onP30.createRetailerFooter.test.tsx` (en / hi / mr).
* **Mechanism** (`src/i18n/`): one typed English catalogue is the source of every key; Hindi and Marathi translate all 386
  (placeholders identical in all three). Server messages (the API stays English) are shown in the chosen language for sign-in,
  retailer and order work; unknown ones are shown exactly as sent. Server field names map to the form's translated labels.
  Names, quantities and amounts inside messages pass through unchanged.
* **The choice — easy to find**: English / हिंदी / मराठी, each in its own script: the **"भाषा · Language" button in the phone's
  bottom bar**, the sign-in page, the side menu and the user menu. An explicit choice is kept on the phone (`localStorage
  sfa-language`) across navigation, reload, sign-out and sign-in; only when nothing was ever chosen does the phone language
  decide the first screen (hi* → हिंदी, mr* → मराठी, otherwise English).
* **Browser translation — discouraged for every choice**: `<html translate="no">` and `<meta name="google"
  content="notranslate">`. **A request, not a guarantee.** When a translation is detected anyway, a warning in हिंदी, मराठी and
  English at the top of every screen and on the sign-in page shows how to stop it and where SADMS's own choice is.
* **Sign-in crash under forced translation — fixed at its cause** (the shared Button no longer inserts its spinner beside the
  label text).
* **A save whose answer was lost is offered back, never re-sent by itself** (sessionStorage, 6 h, same user in the same
  company); a retry of the unchanged submission carries the same submission key; an expired one is never sent by a tap — only
  the explicit "not in the list — save as new" choice starts a new submission. The generic server error does not claim "The
  issue has been logged". A request that got no answer says "Cannot connect to SADMS" (not that the phone is offline).
* **New retailer form stays on the phone's screen at enlarged text** (owner-authorised local fix, 2026-10-25). Cause: when
  the page is wider than the phone (the pre-existing header overflow, §8), mobile browsers widen the layout viewport and the
  dialog — centred at 50 % of that wider layout — opened partly off-screen with Create retailer out of reach (on P32 too). The
  New retailer form (Retailers page and the New Order footer) now centres on the screen itself (`vw`/`vh`; opt-in
  `DIALOG_SCREEN_CENTRED` in `ui/dialog.tsx`, `screenCentred` on `ResourceForm`); on a page that fits the screen the position
  is identical. No text size reduced, nothing clipped; the form body scrolls inside the dialog and Cancel / Create retailer
  stay on screen. Every other dialog is unchanged.
* **A restored retailer draft keeps its address** (owner-approved, found in the same walkthrough): after a lost save the
  reopened form had shop, phone and beat but an empty address line and city (the draft stored the API's nested shape; the
  form fills by field name). `retailerDraft.ts` now turns it back into field names; key and fingerprint unchanged.
* **Longer हिंदी / मराठी text wraps instead of being cut**: dashboard tile labels/hints and the beat bar's "punch in first"
  message (English keeps P32's layout).
* **Unchanged by language**: business data as stored, API field names and stored values (`kirana`, `Pune`, …), submission keys,
  stock / payment / incentive logic, PDFs and Excel exports (English), Ask SADMS's own language setting.

## 3. Wording — review record (`TRANSLATIONS_FOR_REVIEW.md`)

386 texts. **8 owner-accepted** (2026-10-24). **47 corrected** exactly as supplied in an **AI-assisted wording review supplied
by the owner** (2026-10-25, all 378 other entries examined; for `srv.gstin` also the English). **8 corrected after the code
context check** the owner asked for (CREDITED, units, pack size, products-OK threshold, incentive phrases, connection
messages — decisions listed in that file). **323 unchanged after that AI-assisted review.** Genuinely unresolved context-dependent entries:
**none**. This is an AI-assisted language review supplied by the owner — **not** native-speaker certification, not a test of
the application or of business rules, and not production verification or deployment approval. The file submitted for that
review is kept unchanged as `evidence/WORDING_SUBMITTED_FOR_AI_REVIEW_2026-10-25.md` (sha256 b01530f7…).

## 4. Workflow coverage

**Everything a Sales Executive reads in the retailer-to-order workflow is translated**: sign-in; menus, header, bottom bar,
beat bar; dashboard; Retailers list; New retailer form; New Order (shop selector incl. the P31 footer, catalogue, quantities,
cart, totals, review); messages (saved, already saved, uncertain outcome, connection / server, validation and refusals,
session, lockout, stock, credit limit); the order page after saving; the error screen and the translation warning.
**Remains English by design:** stored business data and codes, GST/GSTIN/HSN/KG/PCS, the brand, the word "English" on the
switcher, two screen-reader-only labels of the notification library. **English-only screens outside this workflow:**
Attendance, My Beat Today page and beat-change sheet, Order History list, Products, Sales Reports, Payment / Collection Summary,
Targets, Incentives pages, adding a payment, rate-change dialog, change-password, notification contents, admin-only screens,
PDFs and Excel. Digits stay Latin.

## 5. Deployment (owner approval §A first; production all-clear from the other sessions first; P32 is live)

```
cd ~/release_staging/P30_NATIVE_LANGUAGE_SE_WORKFLOW_2026-10-23
bash tools/1_preflight_readonly.sh                 # PREFLIGHT: ALL PASS (live = P32) — FAIL → stop, no backup, no rollback
BK=$(bash tools/2_backup_before_release.sh)        # index.html (P32) + public_html hash list, verified
bash tools/3_install_frontend.sh                   # new assets, index.html last, every file 644
bash tools/4_post_deploy_server_check.sh "$BK"     # SERVER CHECK: ALL PASS — run once
```

The tools use no process substitution or `/dev/fd` (absent on the server; cause of P32 attempt 1) — rehearsed with `/dev/fd`
removed. Step 1 stops if the live index is not P32's (e.g. if anything else, such as a standalone P31, had been deployed).

## 6. Rollback — `tools/9_rollback.sh <backup dir> [--check]` → exactly the P32 frontend

Guarded (refuses on a newer release backup, an index.html that is neither P32's nor P30's, or src/ ≠ P32). Restores the
P32 index.html; nothing else to undo. A saved language choice stays in the browser, unused by P32. Order once P30 is live:
**P30 → P32 → P29b → P29a → P29 → P28d** (P32's rollback refuses while P30 is live; after P30's rollback P32's own check is
ALL PASS and its rollback is allowed again — rehearsed).

## 7. Verification (evidence in `evidence/`)

| Check | Result |
|---|---|
| Frontend | `tsc` clean; vitest **1093/1093** (97 files: P30, P31's footer test, P32's tests, P29b submission safety); test D4 now also types an address and city and fails without the draft fix (verified) |
| New retailer form at enlarged text — real taps only (Playwright, phone emulation, NOT a real phone; preview build of the same source, local backend, 0 external requests) | **24 runs ALL PASS**: Retailers page and New Order footer × en / hi / mr × 320 and 412 px × 100 % and 150 % text — dialog and Cancel / Create retailer inside the visible screen (320 px at 150 %: dialog x 24–296, y 32–768 on 320×800; before, on the P32 build: x 112–384, y 251–987, `reach_baseline_p32.log`), root text size unchanged, body scrolled to its end, Cancel tapped, Create retailer tapped with the connection dropped → form kept, reopened with the draft incl. address, same submission key, created once (201), language unchanged — `reach_matrix_p30.log`, `screens_dialog/` |
| Placeholder parity | 386 keys in en / hi / mr, identical placeholders in every text |
| P31 footer — browser check (Playwright; en / hi / mr × desktop 1366, Pixel 7, Pixel 7 at 150 % text, 320 px, 320 px at 150 %; API mocked, 0 external requests) | **811 checks ALL PASS** on this build — `browser_check_P31_footer.log`, `browser_footer/` |
| Walkthrough — Playwright Chromium, Android phone emulation; **NOT a real phone, NOT real Chrome translation**; preview build of the same source (API `/api/v1`, local P32 backend, 0 external requests) | 7 runs at 412 px (Hindi phone, Marathi phone, translation model on, English chosen + model, मराठी chosen on a Hindi phone, translation forced with हिंदी and with English): every run completed, 0 error screens, one retailer and one order saved per run, warning shown when forced. 5 runs at 150 % text (320 / 412 px; हिंदी, मराठी, English): the New retailer form now opens on screen and the retailer is saved (201) in every run (before: never reached); the automated New Order and sign-out taps stop because Playwright's click misaims once the page is wider than the screen — with touch taps at the buttons' on-screen positions the whole order completes at 320 px / 150 % in all three languages (order 201; `order_reach_320_150.log`). Sign-out sits in the header (overflow follow-up, §8) — `NATIVE_MATRIX_SUMMARY.txt`, `P32_BASELINE_MATRIX.txt`, `LAYOUT_NARROW_LARGE_TEXT_2026-10-25.md`, `screens/` |
| Independent check by codex-crm-cc — **of the superseded build 6f9681e5** (2026-10-25; `work/P31_new_order_create_retailer_footer/combined_verification/final_6f9681e5/REVIEW.md`). **Re-review of 34b59bd7: requested, pending** (result added here when received) | SHA256SUMS verifies (480, none extra/missing); independent rebuild from a copy of the tree byte-identical (84 files, 6f9681e5); frontend-only scope = the 32 src_patches; NewOrderPage 2b6a3aad; P32 Dashboard/Orders additions present; vitest 1093/1093 + tsc; en/hi/mr footer browser check on the shipped bytes (desktop, Pixel 7, 150 %, 320 px, 320 px at 150 %) **625/625**; overflow ≤ P32 on / and /orders/new; tools reviewed |
| Package rehearsal, `/dev/fd` removed (P29a state → P29b with its own tools → P32 with its own tools = live → P30), DB `sim_prod_p30_on_p32` | `evidence/rehearsal_P30_on_P32.log` — preflight stops on a non-P32 index or backend change; 1–4 ALL PASS; backend = P32; booking cards answer; repeated order replayed; P32's rollback refuses while P30 live; guard refusals; rollback → P32 with P32's own check ALL PASS; redeploy ALL PASS; 84 files 644. Rehearsed 2026-10-26 on build 34b59bd7 with the package sealed as SHA256SUMS dd2a9f2e6460f688… (preflight checksum check PASS); afterwards only this log and this MANIFEST row were added before the final seal; the P32 package's SHA256SUMS verified before and after |

## 8. Known limitations (not fixed in P30)

1. **Mobile header overflow — pre-existing in P32, separate follow-up (owner decision 2026-10-25).** At 150 % text, or on a
   320 px phone in English, the top bar's right-hand group does not fit and the page scrolls sideways (P32: 495 px at 150 %,
   330 px at 320 px). P30 adds **no additional overflow** (हिंदी / मराठी are narrower than P32's English). The New retailer
   form no longer suffers from it (§2); other screens can still be scrolled sideways at 150 % text until the follow-up.
2. Stored names (shops, retailers, beats) are still cut with an ellipsis in narrow places (by design, as on P32).
3. Browser translation can still be forced by a person; SADMS then shows the warning.

## 9. Before and after release

1. Owner approval of the exact paragraph in §A; all-clear from the other sessions before any server access.
2. After deployment: owner look-only checks (`POST_DEPLOY_CHECKLIST.md` A, incl. A7 footer and A8 P32 cards) and one
   coordinated real workflow on Demo Exec's phone in Hindi or Marathi (B) — only then is his incident resolved.
3. Records SO/2026-27/02261, SO/2026-27/02262, RTL742539 and RTL755971 are not changed by P30.

## A. Approval wording (the owner copies this exactly to authorise production — not yet approved)

The package's `SHA256SUMS` cannot be named inside this file (it covers this file); its sha256 is given next to this paragraph
when presented for approval.

> **I approve deployment of P30_NATIVE_LANGUAGE_SE_WORKFLOW_2026-10-23 — SADMS's own English / हिंदी / मराठी for the Sales
> Executive workflow, including P31's New Order "+ Create New Retailer" footer — to sadms.shop on top of the deployed P28d +
> P29 + P29a + P29b + P32 state (src/ 104 files as in backend/EXPECTED_LIVE_SRC.sha256 with routes.php
> 05dd55a220d8fd9131d2c8bc98a00de50bc014cfdca79be9be86c3c1f9f18b81, ledger 34, frontend index.html
> 781610b61b13cc4dfe7e5b34474999e283eee986853dd9e8d1996c499de598ff, and no later deployment), consisting only of the frontend
> build index.html sha256 34b59bd76387c59aa2914aa2053989b698574f30865e08e1ea91df9c34a31f11 with the 84 files listed in
> frontend/UPLOAD_FILES.sha256 (sha256 8bba1b4f189fcc3d4caf516e9dd643a91b3bb7782f91ace71527c9c4c03941f6; 66 new assets), installed
> with tools/_p30.sh 5e6b03dd82ec995c252bfdabb6cf479b8a1e5a11f5d293727c6d9f3928ce93b1, tools/1_preflight_readonly.sh
> 42ffb8c88c9cbb8ea695955e75c7c66755154c09bcfa1822e30b55ec44411971, tools/2_backup_before_release.sh
> 47f4dbc9e110f9018e4e3275c1ea10f48416de9a2ce5a292688c29dc26a51ad4, tools/3_install_frontend.sh
> 910011f5ecbb1cfc5df8a5da5287b96e31568b0aa1022f588fb62e56e9149489, tools/4_post_deploy_server_check.sh
> d4fa02a93de69d1f4a93628255d3564f0ff99ce1117d0a51d76dbd3e6b7b55d7 and, if needed, tools/9_rollback.sh
> dd64e53f5368e1bed2c9222d1d2f1e342921f134cb7946235e4fd09e5094ea28 — with no backend file, no migration, no new dependency and no
> change to business data, stock, invoices, payments, credit notes, returns, CA/Tally exports, PDFs or Excel exports, P32's
> Today's Bookings cards, or the P29b submission-key protection. The wording is recorded as 8 texts accepted by me plus an
> AI-assisted review I supplied — not native-speaker certification. The mobile header overflow stays a separate follow-up.
> Step 1 must confirm, read-only and fresh, the deployed P32 state; if it fails, stop without backup or rollback. Step 2 must
> complete and verify the backup; every installed file must be mode 644; step 4 must pass in full on its single run. If a step
> fails after changes began, run tools/9_rollback.sh --check first and roll back only if it passes; never force a refused
> rollback. Do not change coupgrade.com or the CRM. Demo Exec's incident stays open until a real workflow on his phone is
> verified.**
