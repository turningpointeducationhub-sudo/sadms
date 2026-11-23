# P28b — post-deploy checklist (owner, signed in as Super Admin)

**Only look.** Do not press Verify & Approve, do not cancel an order and do not complete a plan just to test: in
production each of those is a real transaction. The receipt itself was exercised on the rehearsal and the preview.

1. **Vehicle Plans → a COMPLETED plan (completed before today).** Trip Stock Reconciliation looks as it did with P28a,
   plus the columns **Damaged (held)** and the merged **Not attempted**. On this older trip, "Not attempted" still says
   *no return record* — nothing was backfilled.
2. The **Record Receipt** button is shown when something on the trip is waiting to be received. Open it and **only
   look**: each line shows order, source ("Not accepted — …" or "Never attempted — recorded at trip completion"), not
   back, Saleable and Damaged boxes, the receiving godown preselected. Type `0.5` against a BAG/PCS line: "whole numbers
   only" and Review stays disabled. **Close** the dialog (nothing is saved before Verify & Approve).
3. **Orders → an order on a dispatched or recently completed vehicle trip**: the grey note *"Cancel is not available: …
   Receive them on Trip Stock Reconciliation, then use Close Remaining Quantity …"* and no Cancel button.
4. If an order is still Dispatched from a trip that was completed **before** P28b went live (its stop was never
   attempted), open it: the legacy exception is **disabled**, so the grey note says it is not enabled and points to
   Release for Re-planning or Close Remaining Quantity (the latter does not put goods back into stock); there is no
   Cancel, no "Out for Delivery" and no "Delivered" button. Do not submit anything.
5. On an order with a pending return, **Receive Rejected Return** offers **Damaged (held)** in Disposition (do not submit).
6. **Reconciliation Excel** downloads with the Damaged and Expected Back columns; the Vehicle Plan Summary and P27
   exports are unchanged.
7. On a phone, Record Receipt shows one card per line with Saleable / Damaged side by side.
8. After the next real trip is completed in normal work: its never-attempted goods appear as "recorded at completion"
   and can be received; saleable goods raise stock once, damaged goods do not.
9. On an order whose trip is completed and which was never attempted: the header shows **no** "Out for Delivery", no "Delivered"
   and no Cancel; Delivery Reconciliation offers Close Remaining Quantity and Release Remaining for Re-planning (do not submit).
10. On the server: `bash tools/7_reconciliation_mode.sh status` shows the go-live time, writes ACTIVE and the exception
    DISABLED; `bash tools/8_retire_superseded_rollback_tools.sh` (dry run) shows the three listed scripts as ALREADY
    RETIRED and `problems: 0`; `~/release_staging/_P28B_retired_rollback_tools/RETIRED.sha256` lists the three originals.
11. Optional anonymous check: `POST /api/v1/vehicle-plans/<id>/stock-reconciliation/receipts` without sign-in answers 401.

Report anything unexpected. If something looks wrong once P28b has been used: **recovery mode, not rollback** —
`bash tools/7_reconciliation_mode.sh pause-receipts "<why>"` and `RECOVERY.md`.
