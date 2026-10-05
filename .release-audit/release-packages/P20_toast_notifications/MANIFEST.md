# P20 — Notifications no longer cover buttons (frontend only)

**Status: CANDIDATE — NOT DEPLOYED. Awaiting owner deployment approval.** No backend, routes, schema, migration, data,
permission, API-call, order-transition, payment, refund or stock change.
Baseline = live frontend `index.html` `b84fd5609686884721e531ceaeed160ecd61dfbecb90c839a77e95c4c15a06af` (P13), confirmed by a
read-only listing on 2026-10-01T13:36:55Z. Rebuilding the baseline source (this package's patches reverted) reproduces
that `index.html` byte-for-byte, so the candidate is exactly **live + the 6 files below**.
Excluded on purpose: the undeployed local `LoginPage.tsx` placeholder edit (the candidate uses the live copy).

## Problem (reproduced on the exact live build, synthetic data)

Success notifications (sonner, one root `<Toaster position="top-right">`) stacked in the top-right corner, which is
where every page keeps its actions and the header keeps its menus. Clicking Packed › Dispatched › Out for Delivery
left 3 stacked toasts covering **Invoice / Cancel / Delivered** on desktop and **New Order, theme, notifications, user
menu** on phones. On the driver screen the toast covered the stop's buttons. Errors vanished after sonner's 4 s default,
often before they could be read.

**Root cause:** (1) a fixed overlay in the one band that is full of controls on every screen; (2) every success opened
its own toast (no replacement, no cap), so the overlay grew with every click; (3) one short duration for everything.

## Placement (why not just another corner)

| Area | What is there | Free for an overlay? |
|---|---|---|
| Top band | header menus; page actions (status buttons, Invoice, Cancel, New product…) | no |
| Bottom | mobile Home bar (Admin/SE); driver Delivered / Failed / Skip rows; bottom sheets (attendance, beat change, selfie) | no — an earlier bottom-right draft blocked the driver's buttons on 360/390/414 |
| Centre | dialogs (`max-h-92vh`) | no |

No corner is free on every screen, so the toasts now **reserve their own space** (requirement 3): they sit just under the
sticky header, and while they show, a spacer of exactly their height (measured) pushes the page down. An open dialog
is re-centred in the space below them. Nothing is covered, so nothing is blocked.
To avoid buttons jumping under a finger, the space appears when a toast appears (right after the user's own tap) and is
**given back only on the next scroll, route change or resize** — never on a timer.

## Fix (6 files; ~134 added / 3 changed lines incl. comments)

| File | Change |
|---|---|
| `src/lib/toastPolicy.ts` (new) | Installed once: every `toast.success` shares one slot (a newer success replaces the older, 3 s); `toast.error` stays 10 s in its own slot; a caller's own `id`/`duration` wins. The ~160 existing call sites are unchanged. |
| `src/components/layout/ToastDock.tsx` (new) | Measures the toast stack, publishes `--toast-reserve`, renders the sticky `aria-hidden` spacer under the header. Ignores the hover-expanded stack. Keeps scroll position stable. |
| `src/App.tsx` | Install the policy; `<Toaster position="top-right" offset={{top:64,right:16}} mobileOffset={{top:64,left:12,right:12}} visibleToasts={3} richColors closeButton>`. |
| `src/components/layout/AppShell.tsx` | Mount `<ToastDock />` directly after the header. |
| `src/components/ui/dialog.tsx` | Centre in the space below `--toast-reserve` (`top`, `max-h`); identical when no toast shows. |
| `src/index.css` | Long messages wrap inside the toast instead of widening it. |

Kept from the library (sonner 1.7.4, no new dependency): accessible **Close toast** button on every toast, timers pause
on hover/focus and when the tab is hidden, `aria-live="polite"` announcements, no focus stealing, and the container
lets clicks through outside the toasts. Visible stack capped at 3.

| File | sha256 |
|---|---|
| `frontend_src/lib/toastPolicy.ts` | see `SHA256SUMS` |
| `frontend_src/components/layout/ToastDock.tsx` | see `SHA256SUMS` |
| `frontend_src/App.tsx`, `components/layout/AppShell.tsx`, `components/ui/dialog.tsx`, `index.css` | see `SHA256SUMS` |
| `patches/*.diff` (vs live source) | see `SHA256SUMS` |

All 6 patches applied to the exact live source reproduce the package files byte-for-byte.

## Frontend candidate

* `frontend_candidate/dist/` — 138 files; **`index.html` `00c8df69ce22822687b82f2bf0633b62761c1c982dd2d310b6db64c6fa3164c6`**;
  `DIST_MANIFEST.sha256` covers every file.
* Recipe identical to live: `VITE_API_URL=https://sadms.shop/api/v1 npm run build`, Node v26.3.1, same `package-lock.json`;
  `index.html`/`package.json`/`tsconfig.json`/`vite.config.ts` unchanged. Built in a clean tree (live `LoginPage.tsx`).
* Upload manifest vs a read-only hash listing of live `public_html/assets/` (2026-10-01, `evidence/live_readonly/`):
  **111** new (`UPLOAD_LIST_new_assets.txt`), **23** identical on origin (`ALREADY_ON_ORIGIN.txt`), **3** source maps
  kept as they are on origin (`KEEP_ON_ORIGIN_sourcemaps.txt` — same-name maps whose JS is identical; only build-folder
  paths inside differ; **do not overwrite**). Every asset `index.html` references is in the upload or on-origin list.

## Verification

* **Tests:** 74 files / **887 tests pass** (was 72 / 878; +9 new in `frontend_test/`: `toastPolicy.test.ts`,
  `ToastDock.test.tsx`). Mutation check: disabling the reserve makes 2 dock tests fail. `tsc` clean; production build
  clean. Logs: `evidence/vitest.txt`, `typecheck.txt`, `build.txt`.
* **Real Chromium**, exact live build ("before", port 5198) vs exact candidate ("after", port 5199), the real PHP API
  against an isolated throw-away database with synthetic data; every `sadms.shop` request answered locally, everything
  else blocked. Script `tools/toast_check.js`; output `evidence/run_before_live.txt`, `evidence/run_after_P20.txt`,
  `evidence/screenshots/{before,after}/results_*.json`.
  Scenarios: **A** Order Detail Packed › Dispatched › Out for Delivery quickly; **B** Products › Add stock dialog with a
  refused change (error while the dialog stays open); **C** long error repeated 3× (stale Delivered click), then 6 s
  wait and Close-button dismissal; **D** two stock adds in a row; **E** driver "Arrived at This Stop" (phones/tablet).

| Width | Controls blocked by a notification — before (A/B/C/D/E) | after |
|---|---|---|
| 360×780 | 5 / 0 / 8 / 5 / 4 | **0** |
| 390×844 | 5 / 0 / 5 / 5 / 4 | **0** |
| 414×896 | 5 / 0 / 5 / 5 / 4 | **0** |
| 768×1024 | 3 / 0 / 5 / 4 / 3 | **0** |
| 1280×800 | 6 / 0 / 6 / 4 / – | **0** |
| 1440×900 | 6 / 0 / 6 / 4 / – | **0** |
| 844×390 (phone rotated) | 3 / 0 (1 overlapped) / 5 / 4 / 3 | **0** |

  After, on all 33 checks: **0 controls overlapped, 0 blocked**; rapid successes show **1** toast (before 3) and are
  gone after 5 s; errors **still on screen after 6 s** (before: gone) and **Close toast** removes them; dialog stays
  open and usable; no sideways page overflow; keyboard focus never moves to a toast; `aria-live="polite"`; 54/54
  scripted clicks went straight through. The toaster container is no larger than the toasts themselves (the empty-space
  click probe found no points outside them), so it has no transparent area that could swallow a click.
* P13: the touched files are not the ones P13 changed; page width = viewport (0 px overflow) in every scenario at every
  width. The P13 Order-lines/dialog layout check itself (`P13…/evidence/mobile_check.js`) was not re-run.

## Deployment (only after explicit approval) — frontend only

1. Preflight (read-only): live `index.html` = `b84fd560…`; package `SHA256SUMS` and `DIST_MANIFEST.sha256` 0 bad; the 111
   upload targets absent on live; the 23 on-origin files identical.
2. Backup: full `public_html` copy with its own manifest (standing Vite rule).
3. Upload the 111 files in `UPLOAD_LIST_new_assets.txt` to a staging folder, verify hashes, move into `assets/`
   (none pre-exist), verify each server hash and HTTP 200. Do **not** upload the 3 files in `KEEP_ON_ORIGIN_sourcemaps.txt`.
4. Switch `index.html` **last** (staged, hash-verified `00c8df69…`, atomic rename); curl every asset it references.
5. Nothing is deleted. Record in `DEPLOYMENT_LOG.md` "P20".

## Rollback

Restore the previous `index.html` (`b84fd560…`) from the backup by staged atomic rename. P20 deletes and overwrites
nothing, so all P13 assets stay on the server. Frontend-only: no data or backend state is involved; safe at any time.

## Remaining limitations

* When a notification appears, the page below the header moves down by its height (≈ 60–90 px) — this is the reserved
  space doing its job. A second very fast tap on a different button during that ~0.4 s slide could land on the moved
  layout. The space is never taken back on its own, so there is no second jump while reading.
* An empty band stays under the header after the toast closes until the next scroll/navigation (intentional, see above).
* While a notification slides in over an open dialog, the dialog moves down with it (≈ 0.5 s); the dialog's top edge
  can briefly sit under the toast during that slide (seen once at 844×390; settled screen clear).
* `/login` and `/change-password` have no app header, so there is no reserve there; the only toast those pages can show
  is the one success after a password change, which floats at the top for 3 s.
* Three identical errors (e.g. tapping a refused button repeatedly) still show as a stack of 3 (capped); identical-error
  merging was left out to keep the change small.
* Checked in Chromium only (desktop + mobile emulation). Owner check on a real phone (Android Chrome / iPhone Safari)
  is still needed — see checklist.

## Owner QA checklist (after deployment, on a phone and a computer; no data needs changing)

1. Open any order that is ready for a status change you would make anyway, change it: the green message appears under
   the top bar and the page buttons move down; nothing covers them. A second change replaces the message instead of
   adding another.
2. Products › Add stock › type a quantity that would make stock negative › Save: the red message stays about 10 s, the
   dialog stays open below it, and the × on the message closes it.
3. Driver phone: "Arrived at This Stop" — the message must not cover Delivered / Failed / Skip.
4. Turn the phone sideways and back: no sideways scrolling; dialogs still fit.
Failure = any button hidden or unclickable behind a message, sideways scroll, or an error that disappears before it can be read.

## Phone preview (local only, added 2026-10-01 — not a deployment)

`tools/preview_server.js` serves `frontend_candidate/dist` unchanged on disk to the local Wi-Fi (port 5300). In memory
it replaces the compiled `https://sadms.shop` API address with the preview's own `/api/v1`, which forwards to the
local PHP API (127.0.0.1:8941) and the isolated Docker database `sadms-toast-db` (127.0.0.1:3399, synthetic data
from `tools/seed_demo.php` + `tools/preview_fixtures.js`). A `connect-src 'self'` Content-Security-Policy makes the
phone's browser refuse any other connection. Smoke check through the Wi-Fi address: 31/31 requests to the preview
host only, 0 refused, served `index.html` = `00c8df69…`. Fresh data: `tools/preview_reset.sh`. Runtime logs and
ids are in `preview/` (not part of the checksummed package).
