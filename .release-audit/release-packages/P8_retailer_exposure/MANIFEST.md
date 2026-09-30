# P8 — Retailer credit exposure (backend controllers + frontend; needs P2+P3, independent only of P4–P6)

**Purpose.** Exposes the corrected credit-exposure figure (`RetailerExposure`, shipped in **P3** — see that
package's own manifest for the full calculation and its verification) through the two screens that used to
compute the wrong thing from the raw `retailers.outstanding_amount` column: the retailer's own "Credit
available" card and the New Order screen's pre-submit "Credit remaining" warning. **A different problem
domain from P4–P6** (credit/payments, not vehicle planning) — it does not read anything P4, P5 or P6 add, and
does not need them. **It is NOT independent of P2 or P3** — see Dependencies immediately below.

**Baseline to verify before ANY package** (production 2026-09-21): `src/` = 67 files unchanged since the assessed 7G3 baseline; `src/routes.php` sha256 `f3b5dbf85a6b1749a3883f4d731ec537c7a22453185a12feba0447579e5e8414`; live `public_html/index.html` = 7G4 `115955ce77b6b5828b6aa8525db4a63cf5f2216c7b951d8d960ccc6b0935afda`. If any differs, STOP and re-baseline (a package is only valid against the baseline it was built from).

## Dependencies
**P3 applied, and therefore — transitively — P2 as well**, since P3 itself requires P2 (P3's own manifest,
"Dependencies": P2 applied). P8 is not independently deployable before P2/P3: `Domain/RetailerExposure.php`
and `OrderService.php`'s own credit-limit gate are P3's own files; without P3 live,
`RetailerController.php`/`DashboardController.php` below would reference a class that does not exist.
Independent of P1's own subject matter (company settings), but **P1's frontend must already be
live** for the same reason every other frontend-touching package needs it: this package's frontend changes
ship inside the SAME single dist build P1 uploads (see "Frontend" below) — there is no separate P8 upload.
**Summary: P1 (frontend) → P2 → P3 → P8.** Independent only of P4, P5 and P6.

## Inventory (backend)
| File | sha256 | Action |
|---|---|---|
| `src/Http/Controllers/RetailerController.php` | `2da92862823d…` | REPLACES production file: adds the creditExposure field to present()/index()/options() (batched, one query per page — never N+1) |
| `src/Http/Controllers/DashboardController.php` | `ab02c1ebbd27…` | REPLACES production file: adds the exposure field to myOrders(); available/usedPercent now computed from it |

## Frontend — no separate upload; ships inside P1's dist build
`NewOrderPage.tsx` and `RetailerDashboard.tsx` are compiled into the SAME single-page-app bundle P1 already
uploads whole (React apps cannot be deployed as individual changed source files). Both changes are written to
**degrade safely on old data, independently of whether P3/P8's backend has been deployed yet** — this was
verified, not assumed (`test/NewOrderPage.creditCheck.test.tsx`, `test/RetailerDashboard.creditHint.test.tsx`).
**Correction, same day:** an earlier version of `RetailerDashboard.tsx` fell back from `credit.exposure` to
`credit.outstanding` for the hint text only, leaving `available`/`usedPercent` themselves unguarded (present
on a pre-fix backend, but computed the OLD wrong way — showing them would be indistinguishable from the
correct figures). That fallback is removed; the gate now covers the WHOLE card.
* `NewOrderPage.tsx`: the client-side `creditRemaining = creditLimit - outstandingAmount` calculation (the
  frontend half of the same confirmed defect) is **removed entirely**. The warning box now renders only when
  the API response carries a `creditExposure` field; on a backend from before this fix (field absent) the box
  does not render at all — never NaN, never an invented "no debt", never a silent fallback to the removed
  calculation. The real credit-limit decision always happens server-side regardless.
* `RetailerDashboard.tsx`: the ENTIRE "Credit available" card — value, progress-bar tone, and hint — is gated
  on `credit.exposure`'s presence. Present: shows the real figures (`available`/`usedPercent`, now correctly
  computed server-side from exposure). Absent (a backend from before this fix — exactly today's live response
  shape): the card shows an explicit "Not available yet" state (dash value, no progress bar, neutral tone) —
  never the stale `available`/`usedPercent` a pre-fix backend still sends, never NaN, never invented zero debt.

**Practical consequence:** P1's frontend (which now also carries these two pages) can be deployed BEFORE P3/P8's
backend with zero behavioural change on either screen from what is live today (an explicit "unavailable" state
where the New Order page previously showed nothing extra and the dashboard previously showed the always-wrong
figures) — never a WORSE or misleading state than before this fix. The corrected numbers appear the moment
P3+P8's backend follows. See P1's own manifest for the current build's hashes (`index.html` `3d6f1bc4ae6a5a036aa4ce4da5469e9c9d7f93424223a169909c7a7132783174`, main
JS `index-CsJzjqx2.js`) — this package does not restate them; deploying P1 again is what carries these two page changes
live, whenever that happens relative to P8's own backend deploy.

## What changes for live users
* The retailer's own dashboard "Credit available" card shows what they actually still owe, not a number that
  only ever grows — and shows an honest "not available yet" rather than a stale figure until the backend that
  computes it correctly is live.
* The New Order screen's pre-submit credit warning agrees with the actual server decision (previously it
  could show "exceeds limit" for a retailer the backend would in fact accept, or vice versa in principle).
* `RetailerController::index()`/`options()`/`show()` gain one field, `creditExposure` — additive only, nothing
  removed, `outstandingAmount` still present and unchanged.

## Verification — kept separate
* **Local (done):** the calculation itself is P3's own `test_retailer_exposure.php` (17/17, see that
  manifest, including the cross-order counterexample and its fix) — not repeated here. This package's own
  surface: `NewOrderPage.creditCheck.test.tsx` (4/4) and `RetailerDashboard.creditHint.test.tsx` (6/6, an
  older-backend response shape and the P8 response shape for the identical real-world state, side by side) —
  both revised same day to remove the fallback and cover the whole card — plus the full frontend suite
  825/825 (67 files), tsc clean, `php -l` clean on both controllers.
* **Mocked browser:** `browser_checks_phase8.js` 12/12 and the 7G4 driver/plan-create matrix 192/192, both
  re-run against the exact final candidate build these two pages are compiled into.
* **Production read-only at deploy:** `php -l`; `GET /retailers/options` response shape unchanged except the
  additive `creditExposure` key; `GET /dashboard/my-orders` likewise for `exposure`.
* **Authenticated / real-transaction (OWNER):** open the retailer's own dashboard and the New Order screen
  for a retailer with a real credit limit and a real balance; confirm the two numbers agree with each other
  and with a manually reasoned "delivered minus paid" figure.

## Rollback — three questions
* **Disable future access:** restore the backed-up `RetailerController.php`/`DashboardController.php` — the
  `creditExposure`/`exposure` fields disappear from the API responses. The frontend (still live, unchanged)
  then behaves exactly as it does on a pre-P8 backend: the New Order warning box stops rendering and the
  WHOLE dashboard credit card shows "Not available yet" (verified above, not merely assumed) — no error, no
  NaN, no stale/misleading figures, no regression to a WORSE state than before P8, only a return to the
  explicit-unavailable state this fix always shows in that circumstance.
* **Restore compatible code:** as above — no other file depends on these two controllers' new field.
* **Data already written:** none — this package writes nothing; `creditExposure`/`exposure` are computed
  fresh on every request, never stored. Risk: low.
