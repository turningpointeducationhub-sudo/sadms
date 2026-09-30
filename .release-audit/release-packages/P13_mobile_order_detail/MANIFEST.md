# P13 — Order Detail mobile-width fix (frontend only)

**Status: DEPLOYED 2026-09-27T09:11:57Z (server UTC); live `index.html` = `b84fd5609686884721e531ceaeed160ecd61dfbecb90c839a77e95c4c15a06af` — see `DEPLOYMENT_LOG.md` "P13". Backup `~/sadms_release_backups/pre_p13_20260927_083857Z/`. Owner phone QA pending.** No backend, routes, schema, migration or financial change.
Baseline = the live frontend `index.html` `7239f69eb6fd6b3840542bfd49cc39550bba7bf31575aff1c783eacc5605ff3b` (P12 build).
The local source was verified identical to that build's source before the change.

## Problem (reproduced on the exact live build)

Order Detail was wider than a phone screen: **726 px** on 360/390/414 px viewports with long names (the 624 px reported
earlier was with short names). Two causes:

1. **Mobile:** the page's two grid columns keep CSS's default `min-width: auto`, so the Order lines table (and the
   reconciliation / credit-note tables) stretched the whole column instead of scrolling inside the wrapper it already had.
   On the live build at 390 px this pushed **Reverse, Close Remaining Quantity, Record completed refund, the credit-note
   row and Download credit note PDF** off-screen, and 17–22 amounts were clipped.
2. **Desktop:** in the narrow right column the credit-note **View / Download credit note PDF** buttons could not wrap, so
   "Download credit note PDF" ran off-screen (page 1,346 px on a 1,280 px screen).

## Fix (smallest possible, 2 files, 9 changed lines)

* `apps/web/src/pages/OrderDetailPage.tsx` — `min-w-0` on both grid columns (plus an explaining comment). Wide tables now
  scroll inside their own existing `overflow-x-auto` containers.
* `apps/web/src/components/orders/CreditNoteSection.tsx` — `flex-wrap` on the credit-note PDF button row.

No global `overflow-x: hidden`, no page shrinking, nothing removed. Payments, statuses, refund safeguards, closure/return/
release controls and their capability gates, driver forms, proof of delivery, invoice PDFs and vehicle-plan exports are
untouched (no other file changed).

| File | sha256 |
|---|---|
| `frontend_src/pages/OrderDetailPage.tsx` | `8075b97db8f812059c0bdf067dc5f3e3825dcd0b50850caf182a0e6c0b353b53` |
| `frontend_src/components/orders/CreditNoteSection.tsx` | `977e117d1eea73da1b6fd4eebfabeeb0dbd79a05dba6776562d33fff79e0f2cd` |
| `patches/pages_OrderDetailPage.tsx.diff` (vs live source) | `a14a0d6c32942455fd19b06954f863bd6e4adaa2951a950fdb55a7ae4d512825` |
| `patches/components_orders_CreditNoteSection.tsx.diff` (vs live source) | `2fd79cdfd1a789ad7b10a188acd279c7685213784e5b8b61320aa445eeff6db7` |

Both patches applied to the exact live source reproduce the package files byte-for-byte.

## Frontend candidate (built in a dedicated step)

* `frontend_candidate/dist/` — 138 files; **`index.html` `b84fd5609686884721e531ceaeed160ecd61dfbecb90c839a77e95c4c15a06af`**;
  `DIST_MANIFEST.sha256` covers every file.
* Recipe identical to the live build: `VITE_API_URL=https://sadms.shop/api/v1 npm run build`, Node v26.3.1, identical
  `package-lock.json`, `index.html`/`package.json`/`tsconfig.json`/`vite.config.ts` unchanged.
* Upload manifest (vs a fresh read-only hash listing of live `public_html/assets/`, 2026-09-27):
  `UPLOAD_LIST_new_assets.txt` **110** new files, `ALREADY_ON_ORIGIN.txt` **27** identical; no filename clashes; every
  asset `index.html` references is present. (Vite chunk names are not stable across builds, so most chunks are
  re-uploaded even though their source is unchanged.)

## Verification

* Frontend: **71 files / 874 tests pass**; `tsc` clean; production build clean.
* Real Chromium against the **exact P13 candidate** and, for "before", the exact live build — synthetic fixtures only
  (long Devanagari retailer/product names, payment and credit-note cards with active + corrected refunds, reconciliation
  with every action eligible); all API calls answered locally, **0 write requests**. Script `evidence/mobile_check.js`,
  raw results `evidence/*.json`, summary `evidence/width_measurements.txt`:

| Build | Width | Page width | Overflowing elements | Clipped amounts | Dialogs fit + all buttons reachable |
|---|---|---|---|---|---|
| live (before) | 360 / 390 / 414 | 726 | 233 / 211 / 208 | 22 / 17 / 17 | no (page behind them too wide) |
| live (before) | 1280 | 1346 | 1 | 0 | no |
| **P13** | 360 / 390 / 414 / 1280 | **= viewport** | **0** | **0** | **yes — 5/5 dialogs** |
| **P13, short 640 px screen** | all | = viewport | 0 | 0 | yes — tall dialogs scroll vertically, Save buttons reachable |
| **P13, actions hidden** | all | = viewport | 0 | 0 | n/a (no action buttons, correctly) |

  Dialogs checked: Record completed refund, Correct refund (with replacement fields open), Close remaining quantity,
  Receive rejected return, Release for re-planning. The Order lines table scrolls inside its card and its last column
  ("Total") becomes visible. Known and accepted: at desktop width the payment-history **Reverse** button sits inside that
  table's own horizontal scroll area in the narrow right column (unchanged from before; reachable by scrolling the table).
* Screenshots: `screenshots/before_live/` and `screenshots/after_P13/` (page at every width; each dialog at 360/390/414;
  short-screen dialogs).

## Deployment (only after explicit approval) — frontend only

1. Preflight (read-only): live `index.html` = `7239f69e…`; backend untouched by this package.
2. Backup: full `public_html` copy with its own manifest (standing Vite rule).
3. Upload the 110 files in `UPLOAD_LIST_new_assets.txt` (none exist on live), verify each hash on the server and HTTP 200.
4. Switch `index.html` **last** (staged, hash-verified `b84fd560…`, atomic rename); curl every asset it references.
5. Nothing is deleted.

## Rollback

Restore the previous `index.html` (`7239f69e…`) from the backup (its assets are all still on the server — P13 deletes
nothing). Frontend-only: no data, balance or backend state is involved, so rollback is safe at any time.

## Mobile QA checklist (owner, read-only, on a phone)

1. Log in as admin on your phone; open **Orders** → any order.
2. The page must not scroll sideways. Scroll down through all cards: every amount and button is fully visible.
3. **Order lines**: swipe the table itself left/right — it scrolls inside its box and you can see the **Total** column.
4. **Payment summary** and **Credit note** cards: Balance, Outstanding and Refund due fully visible; credit-note PDF
   buttons (if an order has a credit note) are both visible (they may sit on two lines).
5. If an action button is shown on an eligible order (Close Remaining, Receive Rejected Return, Release, Record completed
   refund), tap it only to **open** the dialog: it fits the screen, scrolls if long, and **Cancel/Back** is reachable —
   then close it without saving.
6. Turn the phone sideways and back: still no sideways scrolling.
Failure = any sideways page scroll, a cut-off amount or button, or a dialog whose buttons cannot be reached.
