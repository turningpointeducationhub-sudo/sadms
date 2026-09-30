# User guide

What each role can do, and the order to set things up in.

---

## Setting up a new distributor

The order matters — a product cannot be created before the things it references
exist.

**1. Masters** (Admin → the *Masters* section of the sidebar)

| Step | Screen | Notes |
|---|---|---|
| GST rates | Masters → GST Rates | 0 / 5 / 12 / 18 / 28 are pre-loaded. Mark the one you use most as default |
| Units | Masters → Units | PCS, BOX, CTN, KG, LTR are pre-loaded |
| Categories | Masters → Categories | Beverages, Snacks, Dairy … |
| Brands | Masters → Brands | the principals you carry |
| Areas | Masters → Areas | the towns or zones you cover |
| Routes / Beats | Masters → Routes | a beat belongs to an area and has a visit day |

**2. Products** (Products → Add product)

Required: SKU, name, unit, GST rate, and the four prices — purchase,
distributor (PTD), retailer (PTR) and MRP. They must satisfy
`purchase ≤ distributor ≤ retailer ≤ MRP`.

Set **Weight (KG)** honestly. Every KG-wise report, target and incentive is
computed from it.

**Product image** — drag a file in or click *Choose image*. JPEG, PNG, WebP,
GIF, AVIF, HEIC, BMP or TIFF, up to 5 MB. It uploads immediately, so a problem
surfaces before you have filled in the rest of the form.

**3. Sales executives** (Sales Executives → Add)

Creates the login and the field profile together. **The password you set is
single-use** — the executive must change it at first sign-in and cannot do
anything until they have.

**4. Retailers** (Retailers → Add)

Assign each shop to a sales executive and a beat. Set a credit limit — orders
that would breach it are refused at capture, with the figures in the message.

To give a shop its own portal login, set **Allow direct ordering** and create a
retailer user for it. With that switch off, the login is refused outright.

---

## Super Admin

**Dashboard.** Active sales persons, total products, monthly sale and approved
POs across the lead row, each with a month-on-month arrow comparing
month-to-date against the same days of last month. Below: today's figures, the
pending queue, sales trend, order-status mix, target achievement, incentive
status and three leaderboards.

**Orders.** Every order, newest first. Open one to see its full status history,
who moved it and when, and to print any of the three documents.

Approve → Pack → Dispatch → Out for delivery → Delivered. Stock leaves on
**dispatch** and the tax invoice is raised at the same moment; an approved order
can still be cancelled with nothing having moved. Delivered weight credits the
executive's target and their incentives.

**Reports.** One report with twelve dimensions — retailer, product, category,
brand, area, beat, salesperson, date, week, month, shop type, state — each
showing KG, volume, quantity, revenue, taxable value and tax. Export to Excel or
CSV.

**Incentives.** Two tabs: *Payable now* and *Schemes*.

**Masters.** The nine reference lists. Deleting is a soft delete, and the code
is released for re-use.

---

## Sales executive

Sees **only their own book** — their retailers, their orders, their figures.
This is enforced in the database query, not by hiding menu items.

**Dashboard.** Today's sales, monthly sale, pending approvals, their retailers,
their target progress and their own incentive status with the shortfall still
within reach.

**Orders.** Capture an order for any shop assigned to them. Orders for a
colleague's shop are refused — the volume, target credit and incentive would
otherwise follow the wrong rep.

They may **cancel** an order. Packing, dispatch and delivery stay with the
office, so a shop's delivery cannot be marked complete without proof.

**Incentives.** Their own earnings, with a line per scheme and how far short any
unearned scheme still is.

---

## Retailer

**Dashboard.** Their own page — not a cut-down admin one.

- **Where my orders are** — a five-stage pipeline from *awaiting approval* to
  *out for delivery*
- Spend this month, credit available against limit, lifetime purchases
- Their sales executive, with a tap-to-call number
- Recent orders, newest first, each linking to its full status history

**Orders.** Only their own, whatever they filter by. They may place an order for
themselves (if direct ordering is enabled) and cancel one.

**Documents.** They can print the purchase order and, once dispatched, the tax
invoice for their own orders.

---

## How incentives work

A scheme book, not a single formula. Each rule picks a **basis** and a **scope**,
and rules **stack** rather than compete.

| Basis | Pays |
|---|---|
| Threshold | a flat amount for each period that clears a bar |
| Per KG / per unit | a rate on delivered volume |
| % of revenue | a share of delivered value |
| Target slab | a flat amount for an achievement band |

| Scope | Applies to |
|---|---|
| All products | everything sold |
| Product / Category / Brand | only matching lines |

**The two headline schemes**

| Scheme | Basis | Period | Bar | Pays |
|---|---|---|---|---|
| Cross 13,000 KG in a month | Threshold | Monthly | 13,000 KG | ₹15,000, once |
| Cross 500 KG in a day | Threshold | Daily | 500 KG | ₹500 per qualifying day |

A rep who delivers 14,000 KG in a month that included four 500 KG days earns
15,000 + (4 × 500) = **₹17,000**.

**Things worth knowing**

- **Qualifying days need not be consecutive.** The scheme rewards the day, not
  the streak — requiring back-to-back days would pay nothing to a rep working a
  normal beat cycle while paying a colleague with the same total. The longest
  run is shown alongside, but it does not gate the money.
- **The bar is inclusive** — exactly 13,000 KG qualifies.
- **Only delivered lines earn.** An order captured but never landed pays nobody.
- **A threshold needs no target row**, so a new executive is covered the moment
  they start selling.
- Guards: `minQuantity` sets a floor, `maxPayout` caps a rule and the row is
  flagged as capped, and slabs are half-open so adjacent bands cannot both fire.

---

## Documents

| Document | Available from | Contains |
|---|---|---|
| Purchase order | order capture | the order as placed |
| Tax invoice | dispatch | full Rule 46 content — both GSTINs, place of supply, HSN per line, tax components, HSN summary, amount in words |
| Delivery challan | dispatch | goods and quantities, **no pricing** |

The challan omits prices deliberately: it travels with the goods and is handed
to whoever receives them.

Documents are generated fresh each time, so correcting an address is reflected
on the next print.

---

## Things that surprise people

**"My new sales executive can't do anything."** The password you set is
single-use. They must change it at first sign-in.

**"The retailer can't log in."** *Allow direct ordering* is off on that shop.

**"Stock didn't drop when I approved the order."** By design. Stock leaves on
dispatch, so an approved order can still be cancelled cleanly.

**"The dashboard shows a big fall on the 2nd."** Month-to-date is compared
against the same number of days last month, so an early month is compared
fairly — a fall shown is a real one.

**"I can't order for that shop."** It is assigned to another executive. Ask the
office to reassign it.
