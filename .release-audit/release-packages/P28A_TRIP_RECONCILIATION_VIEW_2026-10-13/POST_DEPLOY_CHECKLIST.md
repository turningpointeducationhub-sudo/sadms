# P28a — post-deploy checklist (owner, signed in as Super Admin)

Nothing here creates a transaction. Only look; do not record a test receipt in production.

1. **Vehicle Plans → a COMPLETED or DISPATCHED plan.** Below "Delivery Event History" there is a new card
   **Trip Stock Reconciliation** with a status badge. Check vehicle, driver, godown and trip time (India time).
2. The grey note says *"Planned quantities only — physical loading is not recorded"* and explains *"Not attempted"*.
3. Product rows show **Planned / Delivered / Not accepted / Restocked / Written off / Pending return / Not
   attempted**, each with its unit (KG, BAG, PCS). There is no total row across products.
4. Click a product: its orders appear with each delivery attempt (Full / Partial / Cancel Delivery, time, driver,
   reason). An order the driver never reached shows "No delivery attempt recorded on this trip".
5. Compare one order with its own **Orders → order → Delivery Reconciliation** card: delivered, rejected and pending
   figures for that trip agree.
6. **Print / Save PDF** opens the print dialog with the report only (no menus). **Reconciliation Excel** downloads
   `trip-stock-reconciliation_<plan>.xlsx` with 4 sheets. The existing **Vehicle Plan Summary** and its Excel are
   unchanged.
7. On a phone (or narrow window) the card shows one tile per product; "Show orders" expands it.
8. On an order with goods pending return, open **Receive Rejected Return** and type `0.5` against a BAG or PCS line
   (do **not** submit): it says "BAG: whole numbers only" and the button stays disabled. Close the dialog.
9. If the preflight INFO line reported existing fractional returns, open one such order: the history row shows the
   quantity as recorded with "Recorded before whole-unit checking was added".
10. Optional anonymous check: `/api/v1/vehicle-plans/<id>/stock-reconciliation` without sign-in answers 401.

Report anything unexpected; rollback is `bash tools/9_rollback.sh <backup dir>`.
