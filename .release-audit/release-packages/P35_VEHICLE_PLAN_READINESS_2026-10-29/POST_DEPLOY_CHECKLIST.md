# P35 — checks after deployment, and enabling the setting later

The technical verification (tool 5, read-only) is not the owner's confirmation. Record each row in `DEPLOYMENT_LOG.md`,
and leave anything not actually done marked **pending**.

## A. UI checks right after deployment (switch OFF for every company; read-only, nothing is saved)
Signed in as Super Admin, desktop.

| # | Where | Expected |
|---|---|---|
| A1 | Vehicle Plans → New Vehicle Plan | heading **"Ready for Vehicle Assignment"**; Order date from/to = today (India); only **Packed** orders; an Order date column |
| A2 | Quick filter **All dates (pending assignment)**, then **Yesterday** | older Packed orders appear (production had 39 Packed unassigned on 2026-10-29); Approved orders never appear |
| A3 | Change **Plan date (delivery run)** | the list and the order-date filters do not change |
| A4 | Select one, **Select all on this page**, **Select all N matching**, **Clear selection**; then change a filter | the counts follow; selections no longer matching are removed, with a notice. Do not press Save in this step. |
| A5 | Company Settings | card **"Dispatch only through a vehicle plan"** shows **Off**. A Salesperson does not see it. |
| A6 | A Packed order **not** on a plan → order screen | **Dispatched** is still offered (switch off). Do not press it unless the order is really leaving. |
| A7 | One of the 8 waiting plans (e.g. VP/2026-27/00003) | unchanged: same orders, still Planned; no loading check |
| A8 | A historical Dispatched / Out for Delivery order, and a completed plan | open normally; next steps, payments, invoice and driver portal as before |
| A9 | Switch the language to हिंदी and मराठी on New Vehicle Plan and Company Settings | translated labels; the settings card names the button **रवाना**; Yesterday = **बीता कल** / **काल** |

## B. Optional checks that write data (owner's decision, real orders only)

| # | Check | Expected |
|---|---|---|
| B1 | Save a Draft plan with one Packed order that will really go | the order stays **Packed**, leaves the Ready list; no invoice |
| B2 | Remove it from the Draft (or cancel the plan) if it is not going | the order is back in the Ready list |
| B3 | Mark as Planned → Loading check (Matched) → **Dispatch Vehicle** | each order is Dispatched once, with one invoice each |
| B4 | A native Hindi / Marathi speaker reads the New Vehicle Plan and Company Settings texts | wording confirmed (**pending**) |

## C. Enabling the setting for the intended company — ONLY after A (and B, if wanted) and a separate owner approval
Not part of the deployment approval.

1. **Prerequisites:**
   * A1–A9 recorded as passed;
   * the intended company's waiting plans corrected or knowingly left (`WAITING_PLANS_CORRECTION_CHECKLIST.md`;
     re-check each plan on screen first);
   * the warehouse team told that orders will leave only through Vehicle Plans → Dispatch Vehicle.
2. **Owner's separate approval**, naming the company, e.g.:
   *"I approve switching ON 'Dispatch only through a vehicle plan' for company <name> on sadms.shop."*
3. **Sign in as that company's Super Admin** → Company Settings → "Dispatch only through a vehicle plan" → **Turn on**
   → read the confirmation → confirm. The card shows **On** with the time changed.
4. **Verify at once:**
   * a Packed order not on a plan no longer shows Dispatched, and shows the vehicle-plan notice;
   * a Planned plan with a Matched loading check still starts with Dispatch Vehicle;
   * a historical Dispatched order still offers Out for Delivery;
   * if another company exists, its Packed orders still show Dispatched.
5. **Record** the time, the company and who switched it in `DEPLOYMENT_LOG.md`. The audit log also has the entry
   (`vehicle_planning_settings`, off → on).
6. **To undo:** the same card → **Turn off** → confirm. Generic Dispatched is available again at once. No order or plan
   changes either way.
