# The 8 vehicle plans waiting to start — correction checklist (for the authorised admin)

**Nothing here is done automatically. P35 changes none of these plans.** The admin works through each plan in the
existing screens, based on what the warehouse has actually packed.

Source: the read-only production report of 2026-10-29 (`evidence/prod_report_p35_20261029.txt`). All 8 plans belong to
company dae0f79d…. **Orders may have changed since then.** Open each plan and check its orders before acting; the
plan's screen is the current truth.

**Every one of these plans is already refused by the code running today, before P35.** Start Delivery Run (Dispatch
Vehicle) moves orders Packed → Dispatched, and these plans contain orders that are not Packed. P35's new readiness check
(vehicle, driver, phone) blocks none of them: all 8 have an active vehicle, a driver name and a phone.

## Rules that apply to every plan (checked in the code)
1. **Packing:** an order can be marked Packed (order screen → Packed) while its plan is Planned. No Reopen is needed.
   Mark it Packed **only when it is actually packed**.
2. **Removing an order** (cancelled, or not going on this run) needs the plan in **Draft**:
   * a Planned plan → **Reopen to Draft** first;
   * removed orders are released at once. A removed Approved order goes back to Approved, not Ready; it appears in the
     Ready list only after it is packed.
3. **A cancelled order blocks everything until it is removed:** Mark as Planned, a new Loading check and Dispatch
   Vehicle all refuse; the Loading check says "Reopen the plan to Draft and remove it, then check loading". A loading
   check confirmed before the order was cancelled does not let the plan start.
4. **Reopen to Draft cancels the plan's loading check.** After Mark as Planned, a **new** Loading check must be
   confirmed (Matched) before Dispatch Vehicle. None of these 8 plans has a loading check yet, so every one needs one.
5. **Start:** Loading check Matched → **Dispatch Vehicle**. Members go Packed → Dispatched once, with one stock deduction
   and one invoice each. If anything is still wrong, nothing starts and the screen lists every order to fix.
6. **Alternative:** if a plan should not run at all, **Cancel plan** (from Draft or Planned) releases all its orders.
   Plans are never cancelled automatically.
7. **Plan dates:** these plans have plan dates from September and October. The date does not block dispatch. To change
   it, Reopen to Draft first (optional; the admin's choice).

## Per plan
"Packed already" is the plan's order count from the report minus the orders listed as not Packed.

| Plan (status) | Orders | Must be actually packed before marking Packed | Cancelled / to remove | Reopen to Draft needed? | Then |
|---|---|---|---|---|---|
| **VP/2026-27/00003** (Planned) | 4 (1 Packed already) | SO/2026-27/00181, 00182, 00184 (Approved) | none | **No**, if all three are packed. **Yes**, to remove any that will not go | (Mark as Planned if reopened) → Loading check → Dispatch Vehicle |
| **VP/2026-27/00004** (Planned) | 1 | SO/2026-27/00173 (Approved) | none | **No**, if it is packed. If it will not go: Cancel plan (a plan cannot be Planned with no orders) | Loading check → Dispatch Vehicle |
| **VP/2026-27/00011** (Planned) | 4 | SO/2026-27/00677, 00680, 00683, 00688 (Approved) | none | **No**, if all are packed. **Yes**, to remove any | (Mark as Planned) → Loading check → Dispatch Vehicle |
| **VP/2026-27/00014** (Planned) | 4 | SO/2026-27/00148, 00149, 00151, 00168 (Approved) | none | **No**, if all are packed. **Yes**, to remove any | (Mark as Planned) → Loading check → Dispatch Vehicle |
| **VP/2026-27/00015** (Planned) | 7 (5 Packed already) | SO/2026-27/01345 (Approved) | **SO/2026-27/01339 (Cancelled) — must be removed** | **Yes**, always (to remove 01339) | Remove 01339 (and 01345 if it will not go) → Mark as Planned → Loading check → Dispatch Vehicle |
| **VP/2026-27/00016** (Planned) | 3 | SO/2026-27/00259, 00261, 00263 (Approved) | none | **No**, if all are packed. **Yes**, to remove any | (Mark as Planned) → Loading check → Dispatch Vehicle |
| **VP/2026-27/00019** (Planned) | 3 | SO/2026-27/00111, 00112, 00113 (Approved) | none | **No**, if all are packed. **Yes**, to remove any | (Mark as Planned) → Loading check → Dispatch Vehicle |
| **VP/2026-27/00012** (Draft) | 1 | none | **SO/2026-27/00801 (Cancelled) — its only order** | Already Draft | Either Cancel plan (simplest; frees nothing else), or remove 00801, add Packed orders from the Ready list, then Mark as Planned → Loading check → Dispatch Vehicle |

## Before the company's switch is turned on
These plans behave the same with the switch on or off: their orders still leave only through Dispatch Vehicle. The
switch removes only the order screen's Dispatched (रवाना) button for orders **not** on a plan. Correcting the plans first
is still recommended, so the admin's first day with the switch on does not start with refused plans.
