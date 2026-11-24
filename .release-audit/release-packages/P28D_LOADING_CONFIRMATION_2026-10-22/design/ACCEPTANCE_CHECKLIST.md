# P28d acceptance checklist (to be proven before any approval request)

Environment: isolated DB `sadms_p28d_trip_test` on local `sadms-p24-db` (3324), fictional fixtures; Docker readiness and
clock skew checked first; no Docker reset; one suite per database at a time.

| # | Must be shown |
|---|---|
| A1 | Matched check: all lines = plan → MATCHED; writes only the check tables + one audit row (table fingerprint) |
| A2 | Short check: saved as SHORT, dispatch refused; orders, order_items, invoices, stock, reservations unchanged |
| A3 | Over-planned, missing line, extra line, wrong unit decimals, non-PLANNED plan, writes ALL_PAUSED, non-Super-Admin → refused |
| A4 | Replay of the same key → original check; same key with other content → 409; stale basedOnContentVersion → 409 |
| A5 | Invalidation: reopen, plan cancel, draft edit, add/remove order → superseded with reason; member order cancelled (office and sales executive) and closure on a re-planned member → check shown invalid, dispatch 409 |
| A6 | Dispatch refusals (none / short / superseded / version / fingerprint / old frontend without body) → 409 with **zero** writes |
| A7 | Valid dispatch → stock movements and invoices identical to P28c dispatch on the same fixture; loading_evidence CONFIRMED |
| A8 | Repeated dispatch: same key → 200 replay, no second SALE / RETURN_REDISPATCH / invoice / audit; other key → 409 "already dispatched" |
| A9 | Concurrency, 4 rounds each: dispatch vs field cancel; dispatch vs new check; double dispatch → exactly one outcome |
| A10 | Go-live: DISPATCHED/COMPLETED plans → NOT_RECORDED, no check created; PLANNED plan follows Q1 |
| A11 | Complete Plan basis LOADED_CONFIRMED only for confirmed trips; quantities unchanged |
| A12 | Regression: P26, P28b, P28c suites, full backend suite, vitest, tsc unchanged; legacy and P28b/P28c trip views unchanged except the loading label |
| A13 | Rehearsal on a sim_prod clone, installed files 644, recovery drill (pause + fix forward once checks exist) |
