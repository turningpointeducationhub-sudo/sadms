# P28b — dependencies (recorded 2026-10-14)

**Before P28b:** P28A_TRIP_RECONCILIATION_VIEW_2026-10-13 deployed and its post-deploy check passed. P28b's preflight
refuses on any other state (live `src/` must equal the P28a expected state, 99 files; `index.html` 40ab1939…;
`index.php` 52bb17d4… from P25). Never package a later phase from the raw P27 work tree (pre-P25 files).

**Order inside P28b:** preflight → backup → M12 → backend → frontend → server check. M12 is safe under the P28a code
(trigger fills `source_id`); the P28b backend refuses to install without M12; the frontend refuses before the backend.

**What P28b closes from P28a's list:** never-attempted goods are receivable (expectations at Complete Plan); the
dispatched-order cancellation guard; Verify & Approve with receiving godown and verifier; damaged goods held outside
stock.

**Still open after P28b** (design `DESIGN.md` §14–15):

| Gap | Visible in P28b as | Owned by |
|---|---|---|
| No decision on damaged goods (inspect → restock or dispose) | "Damaged — held" (outside stock, counted as resolved for the line) | **P28c** (D1 = a) |
| No correction / reversal of a recorded receipt | — (a wrong receipt cannot be undone in the app) | **P28c** |
| No shortage / missing classification, no driver explanation | "Pending return" stays until received or the line is closed | **P28c** (D3: admin records the driver's explanation, labelled so) |
| No trip sign-off | "All quantities accounted" is derived, not a sign-off | **P28c** |
| Loading not recorded | "Planned quantities only — physical loading is not recorded"; expectations use the planned quantity | **P28d** |
| Trips completed before P28b | unattempted quantity stays a calculation; legacy cancellation exception DISABLED unless the owner enables it (`LEGACY_CANCELLATION_EXCEPTION.md`) | permanent by D4 (no backfill) |
| Never-attempted goods of a trip completed **before** P28b cannot be received back into stock against the order | Release (no stock change) or Close (shortfall, no restock) from DISPATCHED; general stock adjustment outside the order (`LEGACY_CANCELLATION_EXCEPTION.md` §0) | permanent by D4; exception kept disabled (owner, 2026-10-14) |
| Delivery Reconciliation card shows UTC times as local | unchanged | separate small fix (noted in P28a) |

Every later phase must start from **this** package's deployed state (P28a + P28b's nine files + M12), keep recovery mode
(tool 7) working, and ship its own live-state-checking rollback; P28b's step 8 has retired the older rollback tools.
