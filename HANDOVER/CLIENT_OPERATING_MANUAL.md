# SADMS — Client Operating Manual

**For:** the business owner, office administrators, sales executives, drivers and retailers who use SADMS
**Website:** https://sadms.shop · **Manual version:** 1.4 · **Based on the system as inspected on:** 2026-09-29

[← Handover index](README_HANDOVER.md) · [Requirements and status](REQUIREMENTS_AND_DELIVERY_STATUS.md) · [Access, backup and continuity](ACCESS_BACKUP_AND_CONTINUITY.md) · [Training and acceptance](TRAINING_AND_ACCEPTANCE_CHECKLIST.md)

> **How to read this manual.** Screen and button names are written in **bold** exactly as they appear in the application. Where a feature is installed but has **never been used with real business data**, the manual says so. Codes such as *(E07)* point to the supporting evidence in the [Evidence Register](EVIDENCE_REGISTER.md); you do not need them for daily use.
>
> **Screenshots:** none are included. No screenshots could be taken safely without signing in with real accounts. A list of the screenshots still needed is in §10.

---

## Contents

1. [What SADMS does](#1-what-sadms-does)
2. [Who uses SADMS and what each role can do](#2-who-uses-sadms-and-what-each-role-can-do)
3. [The daily business cycle](#3-the-daily-business-cycle)
4. [Module summary](#4-module-summary)
5. [Operating instructions by module](#5-operating-instructions-by-module)
6. [End-to-end workflows with one worked example](#6-end-to-end-workflows-with-one-worked-example)
7. [Business rules in plain language](#7-business-rules-in-plain-language)
8. [Administration and daily operations checklists](#8-administration-and-daily-operations-checklists)
9. [Troubleshooting guide](#9-troubleshooting-guide)
10. [Screenshots still needed](#10-screenshots-still-needed)
11. [Glossary](#11-glossary)

---

## 1. What SADMS does

SADMS is a web application for a wholesale distribution business. It is used in a web browser on a computer or a phone; nothing needs to be installed.

It brings the following work into one place:

| Business problem | What SADMS provides |
|---|---|
| Field staff take orders on paper or by phone | Sales executives place orders on their phone for the shops on their beat, with live product prices, stock availability and bag-size information |
| Hard to know who was working where | Attendance with a selfie and GPS location at punch-in and punch-out; a daily beat (route) for each executive |
| Price changes negotiated in the shop | A rate-change request that the office approves or rejects before the order proceeds |
| Tax documents prepared by hand | Bill, delivery challan and GST tax invoice PDFs generated from the order; invoice numbers are sequential per financial year |
| Loading vehicles and tracking deliveries | Vehicle plans that group orders into a trip, a driver screen for recording deliveries with photo and signature, and delivery history |
| Short deliveries and returns | Recording partial delivery by item, receiving rejected goods back into stock or writing them off, closing an undeliverable remainder, and issuing a credit note |
| Knowing who has paid | Payments recorded against each order, a payment status for every order, and a Payment / Collection Summary |
| Management information | Dashboards, sales reports in 12 views with CSV/Excel export, order summary Excel, and the Vehicle Plan Summary Excel with a Client Report |

**What SADMS automates:** document numbering; GST calculation on every line; stock deduction at dispatch and stock return on permitted cancellation; the tax invoice at dispatch; payment status; limits that stop over-collection; closing forgotten attendance days as "Incomplete" every night; a daily database and delivery-proof backup.

**What still requires a person:** approving, packing and dispatching orders; deciding what happens to short-delivered or rejected goods; issuing credit notes; recording money received and any refund already paid; keeping master data (products, prices, retailers, staff) correct; entering the company's GST details; reviewing reports; and deciding incentive schemes.

**Important limitations and dependencies**

* SADMS **does not send or receive money**. Payments and refunds are records of money that changed hands outside the system.
* SADMS **does not send e-mail or SMS** to customers. The only notifications are the in-app bell.
* SADMS is **not accounting software** and does not export to Tally or file GST returns.
* It depends on internet access and on the hosting account, domain and backup accounts listed in [ACCESS_BACKUP_AND_CONTINUITY.md](ACCESS_BACKUP_AND_CONTINUITY.md).
* **Your company's GSTIN, PAN and address are not yet entered** (checked 2026-09-29). Until they are, tax invoices are printed without them. See §5.3.

---

## 2. Who uses SADMS and what each role can do

SADMS has four roles. The menu each person sees depends on their role, and the server independently refuses anything the role is not allowed to do *(E02, E25)*.

| Role (as shown on screen) | Who | Can view | Can do | Cannot do |
|---|---|---|---|---|
| **Super Admin** | Owner / office administrator (1 active account on 2026-09-29) | Everything | Manage all master data and staff; approve, pack, dispatch, deliver and cancel orders; approve rate requests and beat changes; vehicle plans; delivery reconciliation; payments and reversals; credit notes; refunds; incentives; company settings; all reports | — |
| **Sales Executive** | Field salesperson (14 active) | Own orders ("Order History"), products, retailers, own attendance, My Beat Today, own incentive and targets, Sales Reports and Payment / Collection Summary for own orders | Punch in/out; place orders for assigned shops; request a rate change; request a beat change; add and edit retailers; **add a payment** on own orders; cancel own orders (any stage before Delivered) | Approve anything; reverse payments; issue credit notes; see other executives' orders; vehicle planning |
| **Driver** | Delivery driver (1 active) | **My Deliveries**: own assigned trips only | Mark arrival; record delivered / rejected quantities, photo and signature; mark **Failed** or **Skip** | Place orders (blocked since 2026-09-28); change order status any other way; see admin menus |
| **Retailer** | A shop using the portal (none active on 2026-09-29) | Own dashboard, own orders, products | Place orders for own shop; cancel own orders (any stage before Delivered) | Payments, credit notes, refunds, any other shop's data |

Notes:

* **Sales Executives and Retailers can be signed in on one device at a time.** Signing in on a new phone signs the old one out immediately. Super Admin and Driver can use several devices.
* A retailer can sign in only while **Enable retailer portal login** is ticked on that retailer's record.
* **Retailer portal:** it is part of the delivered scope, but no retailer account is currently active, so it has not been checked with a real retailer login *(E35 §4.5)*.

---

## 3. The daily business cycle

```mermaid
flowchart LR
  S["Setup<br/>products, prices, retailers,<br/>staff, beats, vehicles"] --> A["Morning<br/>executive punches in,<br/>sees today's beat"]
  A --> O["Order entry<br/>executive places orders<br/>(status Pending)"]
  O --> AP["Office<br/>approves (rate requests first),<br/>packs"]
  AP --> V["Vehicle plan<br/>select packed orders,<br/>plan, dispatch<br/>(stock out, invoice raised)"]
  V --> D["Driver<br/>delivers, records quantities,<br/>photo / signature"]
  D --> R["Office<br/>completes the trip,<br/>resolves shortfalls / returns"]
  R --> M["Money<br/>record payments,<br/>credit notes, refunds"]
  M --> RP["Reports<br/>dashboards, collection summary,<br/>Excel exports"]
```

| Stage | Responsible | Where in SADMS |
|---|---|---|
| Setup (once, then as things change) | Super Admin | **Masters**, **Catalogue setup**, **Field structure**, **Company Settings** |
| Start of day | Sales Executive | **Attendance** → **Punch in**; **My Beat Today** |
| Order entry | Sales Executive (or Super Admin / Retailer) | **New order** (the "+" / New order button) |
| Approval and packing | Super Admin | **Orders** → open order → **Approved**, then **Packed** |
| Trip planning and dispatch | Super Admin | **Vehicle Plans** → **New Vehicle Plan** → **Mark as Planned** → **Dispatch Vehicle** |
| Delivery | Driver | **My Deliveries** |
| Close the trip and resolve differences | Super Admin | Vehicle plan → **Complete Plan**; order → **Delivery Reconciliation** |
| Collections | Super Admin / Sales Executive | Order → **Add payment**; **Payment / Collection Summary** |
| End of day | Sales Executive | **Attendance** → **Punch out** |
| Review | Super Admin | **Dashboard**, **Sales Reports**, **Order Summary**, **Vehicle Plan Summary** |

**Current practice note (2026-09-29).** Most orders on production have been moved to **Out for Delivery** by hand from the order screen rather than through vehicle plans, and only 15 orders are marked **Delivered** *(E01-k)*. Because incentives count only Delivered orders, and several reports use delivered value, you should decide how orders will be marked Delivered in future (see [REQUIREMENTS_AND_DELIVERY_STATUS.md](REQUIREMENTS_AND_DELIVERY_STATUS.md#4-outstanding-work-register)).

---

## 4. Module summary

"Production status" uses these words: **In use** = deployed and real business data shows it working; **Deployed, not yet used** = installed on the live site but no real transaction has happened yet; **Partial** = a specific gap exists; **Not delivered** = not part of the application.

| Module | Purpose | Roles | Implementation evidence | Production status | Limitations |
|---|---|---|---|---|---|
| Sign-in and passwords | Secure access; forced password change after an admin reset | All | E03, E04 | In use | No self-service "forgot password"; an admin resets it |
| Dashboard | Role-specific summary | All | E25 | In use | Retailer dashboard not checked with a real retailer login |
| Attendance | Selfie + GPS punch-in/out, self-target, history | SA view; SE punch | E19 | In use (151 records) | Many days are auto-closed as Incomplete because staff forget to punch out |
| Beats (My Beat Today, beat change requests) | Weekly beat per executive; same-day change with approval | SA, SE | E20 | In use | — |
| Products and stock | Catalogue, prices, GST, bag size, stock additions | SA (edit); SE, RT (view) | E09, E24 | In use (58 active) | 13 active products have no bag size (do not count for bag incentives) |
| Catalogue and field masters | Categories, brands, units, GST rates, areas, routes/beats | SA | E02 | In use | Price lists, offers and banners exist in the database but have no menu and are not in scope |
| Retailers | Shop records, photo, GPS, beat, salesperson, credit limit, portal login | SA, SE | E24 | In use (1,056) | Credit limits are all 0, so the credit check is inactive |
| Sales Executives | Staff records, beats by weekday, reset password | SA | E24 | In use | — |
| Vehicles, Drivers, Godowns | Trip resources | SA | E24 | In use | Godown is a starting location only, not a separate stock store |
| Orders | Place, approve, pack, dispatch, deliver, cancel | SA, SE, RT | E06, E07 | In use (1,165 orders) | No **Reject** button (use **Cancel**); order submission has no duplicate-click protection key; executives/retailers can cancel own orders even after dispatch |
| Rate change requests | Negotiated line price approval | SE request; SA decide | E21 | In use (368 requests up to 2026-09-28) | — |
| Documents | Bill, Challan, Tax invoice, Credit-note PDF | SA, SE, RT (own) | E22 | In use (967 invoices) | **Seller GSTIN/address blank until entered**; company logo not printed |
| Vehicle Plans | Build trips from packed orders; dispatch; complete | SA | E10 | In use lightly (13 plans; 6 still Dispatched since 2026-09-19) | — |
| Driver portal (My Deliveries) | Record arrival, delivery, failure, skip; photo and signature | DR | E11 | In use lightly (10 delivery events) | — |
| Partial delivery by item | Record delivered and rejected quantity per product | DR | E11 | **Deployed, not yet used** | — |
| Delivery Reconciliation: Close Remaining / Receive Rejected Return / Release for Re-planning | Resolve short deliveries | SA | E12 | **Deployed, not yet used** | Available only after the trip is **Completed** |
| Payments | Record money received; reverse mistakes | SA add/reverse; SE add | E15 | Deployed; tested on a QA order (4 payments, all reversed); **no live payment yet** | Only CASH, UPI, CHEQUE, BANK TRANSFER |
| Credit notes | Reduce what a shop owes for closed quantity | SA | E13 | **Deployed, not yet used** | Only for quantity that was formally closed; cannot be cancelled in the app |
| Refund register | Record a refund already paid outside SADMS | SA | E16 | **Deployed, not yet used** | SADMS never pays money |
| Payment / Collection Summary | Per-order balance and status | SA, SE (own) | E14 | In use | — |
| Sales Reports | 12 views, CSV/Excel | SA, SE | E02 | In use | Counts Approved → Delivered orders only |
| Order Summary | Order analytics + detailed Excel | SA | E02 | Deployed; production use not evidenced | — |
| Vehicle Plan Summary | Date-wise trips, Excel, Client Report | SA | E02 | Deployed; owner check of the Excel after the 2026-09-24 fix pending | — |
| Company Settings | Seller identity on documents | SA | E22 | **Partial** — details not yet entered | Old invoices keep the details they were issued with |
| Incentives | Scheme rules and calculated incentive | SA manage; SE view | E18 | **Partial** — no active scheme since 2026-08-31 | Counts only **Delivered** orders |
| Targets | Daily/monthly targets | SA, SE | E18 | **Partial** — no target rows after August 2026 | Waiting for an owner decision |
| Notifications | Bell with unread count; live updates | All | E02 | In use | In-app only; no e-mail/SMS |
| Backups | Daily database + delivery-proof copy on the server; encrypted off-site copy | Developer / owner | E31, E32 | On-server daily: running. Off-site: connected and restore-tested, **not yet scheduled** | See continuity guide |
| Mobile apps, SMS/e-mail, payment gateway, Tally/GST filing, multi-company SaaS | — | — | — | **Not delivered** | Future ideas only |

---

## 5. Operating instructions by module

Each module lists: purpose · who · where · before you start · steps · required fields and checks · statuses · what changes · depends on · common errors and recovery · edit/cancel/delete rules · outputs.

### 5.1 Signing in, passwords and sessions

* **Who / where:** everyone · **https://sadms.shop/login**
* **Steps:** enter your **e-mail address or 10-digit mobile number** and password → **Sign in**. If your password was set or reset by the administrator, you are taken to **Change password** first and cannot use anything else until you set a new one (**Set password**).
* **Checks:** 5 wrong attempts within 15 minutes (for the same login **or the same internet connection**) block further attempts until 15 minutes pass. The message "The credentials you entered are incorrect" is the same whether the account or the password is wrong.
* **Common errors:**
  * *"This account has been disabled"* / *"Your account is no longer active"* → the administrator must re-activate the person's record.
  * *"Online ordering is not enabled for your account"* (retailer) → tick **Enable retailer portal login** on the retailer record.
  * *"Your session has expired"* or suddenly signed out on a phone → for Sales Executives and Retailers, someone signed in with the same account on another device. Sign in again; do not share logins.
* **Forgotten password:** there is no self-service reset. The Super Admin uses **Reset password** on the Sales Executive or Driver record. For the Super Admin's own password, a developer is needed if it is lost (keep it in a password manager).

### 5.2 Dashboard

* **Super Admin / Sales Executive:** sales figures, trend chart, top performers, target progress; Sales Executives also see **My Incentive** (this month and last month) and labels such as **Approved Bills** and **Pending Bills** (these count orders by approval status, not invoices).
* **Retailer:** own order pipeline, spend and **Credit available** ("No credit limit set" when the shop has none).
* **Driver:** goes straight to **My Deliveries**.

### 5.3 Company Settings (Super Admin)

* **Purpose:** the seller identity printed on every Bill, Challan, Tax invoice and Credit note.
* **Where:** **Field structure → Company Settings**.
* **Fields:** display name (required), legal name, **GSTIN** (valid format and check digit; first two digits must equal the state code), **PAN** (must equal GSTIN characters 3–12), **State code** (two digits, e.g. 27), address line 1 and 2, city, **PIN** (6 digits), e-mail, phone, logo.
* **Status on 2026-09-29:** legal name set; state code 27; **GSTIN, PAN, address, city, PIN and logo empty.** The screen shows "Documents are missing seller details" until the required ones are filled.
* **What changes when you save:** documents issued **after** saving show the new details. **Every existing invoice keeps the seller details it was issued with** (967 frozen copies for 967 invoices). The **Bill** is not frozen and always shows current details.
* **Limitation:** the logo is stored but not printed on PDFs.
* **Do not** enter placeholder or test values; they will appear on real tax invoices issued afterwards.

### 5.4 Products and stock (Super Admin; others view)

* **Where:** **Masters → Products**.
* **Prerequisites:** the **Unit of measure** and **GST rate** must exist (**Catalogue setup → Units**, **GST Rates**); categories and brands are optional.
* **Add or edit a product** (**Save changes**). Required: **SKU** (unique), **Product name**, **Unit of measure**, **GST rate**, **MRP**, **Distributor price (PTD)**, **Retailer price (PTR)**, **Purchase price**. Optional: barcode, HSN code, category, brand, description, product image (≤ 5 MB), **Prices include GST**, **Weight (KG)**, volume, **Units per case**, **Bag size (KG)** or **Pieces per Bag**, **Minimum order qty**, **Opening stock** (recorded as an adjustment), **Reorder level**, **Active in catalogue**.
* **The price used on an order is the Retailer price (PTR)** unless the retailer is linked to a price list (price lists have no screen and are not in use).
* **Add stock:** the 📦+ icon on a product row → **Movement type**: **Purchase (stock in)**, **Adjustment**, **Damage / loss**, **Return** → **Quantity** (use a negative number to reduce) → **Remarks** → save. The stock cannot go below zero. Every movement is kept in the product's stock history.
* **Stock that is "available to sell"** = stock on hand minus quantities already on Pending, Approved or Packed orders. Stock on hand itself only drops when an order is **dispatched**.
* **Delete:** removes the product from lists (it is kept in history). Past orders keep the name, price and tax they were placed with.
* **Common errors:** "That SKU already belongs to another product" → choose a different SKU. Search finds only what is stored: the current catalogue names are in Marathi (Devanagari), so English words will not match unless you add them to the name.

### 5.5 Catalogue setup and field structure masters (Super Admin)

* **Catalogue setup:** **Categories**, **Brands**, **Units**, **GST Rates** — each needs a unique code; a GST rate percentage can exist only once.
* **Field structure:** **Areas** and **Routes / Beats** (a beat is a set of shops visited on a given day; codes must be unique).
* **Delete** hides the record. A record still used elsewhere cannot be removed ("This record is referenced elsewhere and cannot be removed").

### 5.6 Retailers (Super Admin, Sales Executive)

* **Where:** **Masters → Retailers** (also from **New order** when a shop is not yet registered).
* **Fields:** **Shop name** (required), owner name, **Mobile number** (required on screen, up to 10 digits), shop type, **GSTIN**, **Address line 1** and **City** (required), **Salesperson**, **Beat** (required when a Sales Executive adds the shop), shop photo, GPS location (captured with the phone), **Credit limit (₹)**, **Credit days** (0–365), **Enable retailer portal login** + **Portal password**, **Active**.
* **Effects:** the **Salesperson** is who the shop's orders are credited to when placed by the office or the retailer; the **Beat** decides which executive sees the shop on which day; a **Credit limit** above ₹0 switches on the credit check at order time (§7.4).
* **Current state:** 1,056 retailers; **no retailer has a credit limit**, so the credit check is not active.
* **Delete:** Super Admin only; hides the retailer, keeps their orders.
* **Known data issue:** seven retailers carry an old balance from before SADMS in a field no screen or calculation uses. They await your decision (a real amount owed, not owed, or unknown). Details are in the developer's internal file; nothing has been changed *(E43)*.
* **Limitation:** the retailer mobile number is not forced to exactly 10 digits on the server (this was fixed for Sales Executives only).

### 5.7 Sales Executives (Super Admin)

* **Where:** **Masters → Sales Executives**.
* **Fields:** **Full name**, **Email (used to sign in)**, **Mobile number** (exactly 10 digits, no +91, spaces or dashes), **Employee code** (unique), designation, joining date, reports to, **Areas covered**, profile photo, **Initial password** (8+ characters), **Account active**, and the **weekly beat schedule** (which beat on which weekday, with one default per day).
* **Effects:** creates the sign-in account. The executive must change the initial password at first sign-in.
* **Reset password:** gives a new one-time password (the executive must change it).
* **Offboarding:** untick **Account active** (or delete). The person can no longer sign in; their past orders, attendance and history remain.

### 5.8 Attendance (Sales Executive punches; Super Admin reviews)

* **Where:** **Attendance**.
* **Punch in** (once per day): the phone camera takes a **selfie** (required, ≤ 5 MB), the phone's GPS location is attached, and the executive may enter a **self-target** (KG / litres) for the day. Today's default beat becomes active.
* **Punch out:** a second selfie and location, whether the target was achieved, optional remarks.
* **Admin view:** pick an executive to see their history with photos and location links.
* **Automatic nightly job (00:15 India time):** any day left open without a punch-out is marked **INCOMPLETE**. The punch-in evidence is kept. In September many days ended this way — remind staff to punch out.
* **Common errors:** "You have already punched in today" (one record per day); "No punch-in found for today. Punch in first."; selfie too large or unreadable → retake the photo; location blocked → allow location access in the phone browser.
* **Privacy note:** attendance selfies are stored as images on the website; anyone who has the exact link can open one (links are random and cannot be listed). Decide whether this is acceptable *(OBS-5)*.

### 5.9 My Beat Today and beat change requests (Sales Executive; Super Admin approves)

* **My Beat Today** shows today's beat and its shops.
* **Change beat:** choose another of your own beats and give a **reason** → **Submit request**. The Super Admin approves or rejects it (**Sales Executives** area → beat change requests). The change applies to today only.

### 5.10 Orders

**Where:** **Orders** (Sales Executives see **Order History**) and the **New order** button.

**Place an order** (Sales Executive, Super Admin, or Retailer for its own shop):
1. **New order** → choose the retailer (Sales Executives see only their assigned shops).
2. Search products; the card shows price, available stock and bag size / pieces per bag / units per case. Set the quantity and add to the cart.
3. Review the cart → **Submit Order**. Tap once and wait for the confirmation.

**Checks made when you submit:** at least one product; no product twice (combine quantities); each product active; quantity above zero and at least the product's minimum order quantity; enough **available** stock; retailer active; credit limit not exceeded (only if the shop has a limit). The order receives a number such as **SO/2026-27/00123** and status **Pending**.

**Statuses** (shown on screen): **Pending → Approved → Packed → Dispatched → Out for Delivery → Delivered**, plus **Cancelled**. (A **Rejected** status exists in the system but no screen offers it — use **Cancel** with a reason.)

**Moving an order forward (Super Admin):** open the order and press the green status button shown (**Approved**, **Packed**, **Dispatched**, **Out for Delivery**, **Delivered**). Only the next legal step is offered. *(These buttons are also displayed to Sales Executives and Retailers, but the server refuses them with "Your role cannot move an order to …" — this is expected; see OBS-10.)*

| Step | What SADMS does |
|---|---|
| Approved | Records who approved. **Blocked while a rate change request is waiting.** Payments can be recorded from now on. |
| Packed | Status only. The order becomes the preferred kind for vehicle plans. |
| Dispatched | **Stock is deducted** and the **Tax invoice** (e.g. INV/2026-27/00968) is created once, with your company details frozen on it. |
| Out for Delivery | Status only. |
| Delivered | Adds the order to the executive's target achievement and delivered totals; the order now counts for incentives. |

> **Caution (confirmed by testing, OBS-2):** if a driver has already recorded an **item-by-item (partial) delivery** on an order, do **not** press **Delivered** on the order yourself. Resolve it through Delivery Reconciliation (§5.14). In testing, pressing it counted the order twice in targets and paid incentive on quantity that was never delivered. Since 2026-09-29 the system blocks this and hides the button; the policy for closed shortfalls is still pending ([findings](CODE_FINDINGS_VERIFICATION.md)).

**Cancel:** **Cancel** + reason. The Super Admin may cancel any order before Delivered. **Sales Executives and Retailers may also cancel their own orders at any stage before Delivered** — including after dispatch (confirmed by testing; it has happened 11 times since 4 September). This puts the stock back in the system while the goods are still on the vehicle, and the issued tax invoice remains. Until you decide who may cancel at which stage (OBS-10), ask staff to contact the office instead of cancelling a dispatched order. Since 2026-09-29 the system blocks this for executives and retailers; the office can still cancel (decision pending). After dispatch, cancellation **returns the stock** — but it is refused if (a) any unreversed payment exists ("Reverse existing payment(s) before cancelling this order"), or (b) any part was delivered, returned or closed. A cancelled order's invoice number is not reused or deleted.

**Rate change request (Sales Executive):** on a **Pending** order, open it → **Request rate change** on a line → **Requested rate** and **Reason** → **Submit request**. The Super Admin decides from the rate-request queue on the **Orders** page. Until then, the order cannot be approved and the **Bill** button shows "Rate approval pending". Approval re-prices that line and recalculates the order total.

**Order details screen** shows cards: Summary, **Payment summary**, **Proof of Delivery**, **Delivery Reconciliation** (Super Admin), **Credit note** (Super Admin), **Invoice**, Retailer, and the status history.

**Export:** on the **Orders** list, **Export CSV** or **Export Excel** downloads every order matching the current filters (your own orders only if you are a Sales Executive).

### 5.11 Documents (Bill, Challan, Tax invoice, Credit note)

| Button (Order details) | Document | Available | Seller details |
|---|---|---|---|
| **Bill** | Approved bill / purchase order | Any time (disabled while a rate request is pending) | Current company details |
| **Challan** | Delivery challan | Any time | Current company details |
| **Invoice** | GST tax invoice | Only after **Dispatched** | Frozen at dispatch |
| Credit note card → PDF | Credit note | After a credit note is issued | Frozen at issue |

Invoice totals are exact to the paisa; there is no rounding to the nearest rupee (a 2026-09-04 business decision, applied to all history). Printing is recorded in the audit trail. **An issued invoice never changes.** Corrections are made with a credit note, never by editing the invoice.

### 5.12 Vehicles, Drivers and Godowns (Super Admin)

* **Vehicles:** **Code**, **Registration number** (required), vehicle type, **Max weight (KG)**, **Max volume (LTR)** (used to show how full a trip is), default driver name/phone, notes, active.
* **Drivers:** **Code**, **Name**, **Phone** (exactly 10 digits) required; licence number, notes, active; optional **Login email** and **Initial password** create the driver's sign-in (password must be changed at first sign-in). **Reset password** is available.
* **Godowns:** **Code**, **Name**, address, location, default flag. A godown is the trip's starting point for navigation; it does not hold separate stock.

### 5.13 Vehicle Plans (Super Admin) and My Deliveries (Driver)

**Create a plan**
1. **Delivery → Vehicle Plans → New Vehicle Plan**.
2. Choose the vehicle, driver and godown; tick eligible orders (orders that are **Approved** or **Packed** and not on another active plan, plus any orders released for re-planning). → **Save Draft**. The plan gets a number such as **VP/2026-27/00014**.
3. On the plan: add/remove orders, reorder stops (**Save Sequence**), check capacity and the product loading summary.
4. **Mark as Planned** (you can go back with **Reopen to Draft**, or **Cancel Plan** while Draft/Planned).
5. Make sure every order on the plan is **Packed** (open each order → **Packed**).
6. **Dispatch Vehicle** → confirm. Each order becomes **Dispatched**: stock is deducted and the tax invoice is created. If any order is not Packed, or stock is short, nothing is dispatched and you are told why.

**Driver — My Deliveries** (lists only the trips assigned to this driver; delivery buttons work only while the trip is **Dispatched** and the order is still out for delivery):
1. Open the trip; use navigation links to the godown and each stop.
2. At a shop: **Arrived at This Stop**.
3. **Delivered**: for each product enter the quantity **delivered** and any quantity **rejected** with a reason; take the delivery photo and the customer's signature (or give the reason they are missing) → **Confirm Delivery** → **Finish POD**. If the phone loses signal, use **Retry** / **Retry POD**.
4. **Failed** (reason required: shop closed, customer unavailable, customer refused, address not found, goods damaged, reschedule requested, other) or **Skip** (reason optional). The order's status does not change.

**What each delivery does**

| Driver records | Order status | Money / stock |
|---|---|---|
| Everything delivered | → **Delivered** | Delivered value counted for the shop and the executive |
| Part delivered, part rejected or not delivered | stays **Out for Delivery** | Only the delivered part is counted; stock does not change (it left at dispatch); rejected quantity waits as a **pending return** |
| Failed / Skip | unchanged | none |

**Finish the trip:** on the plan → **Complete Plan** → confirm. This closes the trip only; it does not change orders, stock or money.

**Current use:** 13 plans so far; 6 plans have been **Dispatched** since 19 September and never completed. Complete old trips so reports and reconciliation work correctly.

### 5.14 Delivery Reconciliation: shortfalls and returns (Super Admin)

**Where:** Order details → **Delivery Reconciliation** card. It shows, per product, ordered / delivered / rejected / closed / remaining quantities and every delivery attempt. The action buttons appear **only when the order is eligible right now**; if you do not see a button, the order is not eligible. **These actions have never been used on real data yet.**

| Action | Use it when | Prerequisites | What changes | Undo |
|---|---|---|---|---|
| **Receive Rejected Return** | Rejected goods are physically back at the godown | A rejected quantity is pending return | **RESTOCK**: stock goes up by exactly that quantity. **WRITTEN OFF**: no stock change. Nothing financial changes. | Permanent record; ask a developer |
| **Close Remaining Quantity** | The undelivered remainder will **never** be delivered | Trip **Completed**; quantity remaining | Records a permanent shortfall ("Closed with Shortfall"). No stock, invoice, payment or status change. Makes that quantity eligible for a credit note. | Permanent |
| **Release Remaining for Re-planning** | The remainder should go on a later trip | Trip **Completed**; quantity remaining; rejected goods for that item already received back | The order appears as eligible in **Vehicle Plans**. The new trip carries only the remainder. Re-dispatch takes stock only for goods that had come back. **No second invoice.** | — |

Enter exact counted quantities and a real reason. If a return was entered wrongly, stop and contact your developer — do not try to "balance" it with a stock adjustment.

### 5.15 Payments and the Payment / Collection Summary

**Add a payment** (Super Admin or the order's Sales Executive): Order details → **Payment summary** → **Add payment** → **Amount**, **Method** (Cash, UPI, Cheque, Bank transfer), **Payment date** (not in the future), **Reference** (required for Cheque and Bank transfer), **Remark** → **Save payment**.

* Allowed only once the order is **Approved** or later.
* The amount cannot exceed what is still collectible: before the invoice, the order total minus payments; after the invoice, the invoice total minus issued credit notes, minus payments (net of refunds).
* A double-tap does not create two payments.

**Reverse a payment** (Super Admin): on the payment line → **Reverse** → reason. The original line stays visible, marked reversed. Payments are never edited or deleted; re-enter the correct payment after reversing a wrong one.

**Payment status** of every order (shown on Orders and the summary):

| Status | Meaning |
|---|---|
| **UNPAID** | No money retained |
| **PARTIAL** | Some money retained; something still outstanding |
| **PAID** | Nothing outstanding and money retained |
| **REFUND DUE** | The shop has paid more than it now owes (usually after a credit note) |
| **CREDITED** | Credit notes cancelled the whole invoice and nothing was paid |

**Payment / Collection Summary** (**Performance** menu): one row per order with totals, payments, balance and status; filters include the five statuses. Sales Executives see only their own orders. Retailers do not see payments at all.

**Current state:** no live payment has been recorded yet (4 test payments were entered on a QA order and reversed).

### 5.16 Credit notes (Super Admin)

* **Purpose:** reduce the amount a shop owes on an invoiced order for quantity that was **formally closed** (§5.14). It is not used for price disputes or goodwill amounts.
* **Steps:** Order details → **Credit note** card → **Issue credit note** → enter the quantity for each closed product (up to what is still creditable) → **Reason** → issue. The number is like **CN/2026-27/00001**; the PDF is available from the card.
* **Effect:** **Net receivable** falls by the credit-note value (tax split taken from the original order line). The invoice itself is unchanged. The payment status updates (it may become **REFUND DUE** or **CREDITED**). Stock is not affected.
* **Restrictions:** requires an invoice; requires a closure; cannot be edited or cancelled in the application.
* **Current state:** none issued yet.

### 5.17 Refund register (Super Admin)

* **Use only after you have already paid the shop back** by cash or bank, when the order shows **Refund due**.
* **Steps:** Credit note card → **Record completed refund** → **Amount** (≤ refund due), **Payout date**, **Method** (Cash / Bank transfer), the **cash voucher number or bank transaction reference (UTR)**, which credit note it answers, notes → **Save refund record**.
* **Mistakes:** use **Correct** on the refund line; the original stays visible, marked corrected.
* **SADMS does not send money** and cannot detect a refund paid twice outside the system.

### 5.18 Reports

| Report | Menu | Who | Contents | Output |
|---|---|---|---|---|
| **Sales Reports** | Performance | SA, SE (own) | 12 views: Retailer, Product, Category, Brand, Area, Route / Beat, Salesperson, Shop type, State, Date, Week, Month; measures Orders, Quantity, Revenue, Weight (KG), Volume (LTR); orders from Approved to Delivered (cancelled excluded) | Screen, CSV, Excel |
| **Order Summary** | Performance | SA | Order analytics | Screen, detailed Excel |
| **Payment / Collection Summary** | Performance | SA, SE (own) | §5.15 | Screen |
| **Vehicle Plan Summary** | Delivery | SA | Trips by date, orders and quantities per trip; **Client Report** per trip (one row per order with invoice number; payment columns left blank for handwriting) | Screen, **Download Excel**, Client Report Excel |
| **Orders export** | Orders | SA, SE, RT (own) | All orders matching filters | **Export CSV**, **Export Excel** |

### 5.19 Targets and incentives

* **Incentives** (**Performance → Incentives**): the Super Admin defines schemes. A scheme has a basis (target slab, per KG, per unit, per revenue, threshold, or bag slab), a scope (all sales, or one product, category or brand) and a period (daily, weekly, monthly, quarterly or yearly). Rules add up. **Only Delivered orders earn.** Sales Executives see their own figures on the dashboard (**My Incentive**).
* **Current state:** all three earlier schemes were deleted by the administrator on 2026-08-31; **no scheme is active**, so incentive screens show nothing payable.
* **Targets** (**Performance → Targets**): shows target rows for today and this month. **No target rows exist after August 2026** and the job that used to create them follows a retired KG scheme. Decision pending (keep and redefine, or retire the screen).
* The attendance **self-target** (§5.8) is separate and works.

### 5.20 Notifications

The bell (top bar) shows the last 30 notifications and an unread count; open it and mark all as read. Order status changes appear live without refreshing. No e-mail or SMS is sent.

---

## 6. End-to-end workflows with one worked example

> **All names, quantities and amounts below are illustrative.** Example: **Shop A** (a retailer in Maharashtra), **Executive E1**, **Product P1** sold by the bag at **₹1,000.00 per bag + 5% GST** (2.5% CGST + 2.5% SGST, because the shop is in the same state as the company).

### 6.1 Create a retailer and assign a sales executive

| # | Who | Screen / action | System change |
|---|---|---|---|
| 1 | Super Admin | **Field structure → Routes / Beats**: create beat "Beat North" if missing | Beat available for assignment |
| 2 | Super Admin | **Sales Executives** → E1 → weekly schedule: Beat North on Monday (default) | E1 sees Beat North on Mondays |
| 3 | Super Admin or E1 | **Retailers** → New: Shop name "Shop A", mobile, address, city, **Salesperson** = E1, **Beat** = Beat North, photo + location → save | Retailer created; E1 can now order for Shop A |

### 6.2 Place and process the order

| # | Who | Action | Result |
|---|---|---|---|
| 1 | E1 | Monday: **Punch in** (selfie + location) | Attendance record; Beat North active |
| 2 | E1 | **New order** → Shop A → P1 × **10 bags** → **Submit Order** | Order SO/…/00123, **Pending**. Taxable ₹10,000.00 + CGST ₹250.00 + SGST ₹250.00 = **₹10,500.00**. 10 bags now reserved (not yet deducted) |
| 3 | Super Admin | Open order → **Approved** | Approved; payments now possible |
| 4 | Super Admin | **Packed** | Ready for a trip |

### 6.3 Plan the trip, dispatch, and the invoice

| # | Who | Action | Result |
|---|---|---|---|
| 1 | Super Admin | **Vehicle Plans → New Vehicle Plan**: vehicle, driver, godown; tick SO/…/00123 → **Save Draft** | VP/…/00014 Draft |
| 2 | Super Admin | **Mark as Planned** → **Dispatch Vehicle** | Order **Dispatched**; **P1 stock −10**; **tax invoice INV/…/00968 for ₹10,500.00** created with frozen seller details |

The invoice is created **at dispatch** — not at order entry and not at delivery.

### 6.4 Delivery with a shortfall

| # | Who | Action | Result |
|---|---|---|---|
| 1 | Driver | **My Deliveries** → trip → **Arrived at This Stop** | Arrival recorded |
| 2 | Driver | **Delivered**: P1 delivered **8**, rejected **2** (reason "damaged"), photo + signature → **Confirm Delivery** | Order moves to **Out for Delivery** and stays there. Delivered value **₹8,400.00** (8/10 of ₹10,500) counted for Shop A. 2 bags = pending return. **No stock change, no new invoice.** |
| 3 | Super Admin | Plan → **Complete Plan** | Trip closed; nothing else changes |

### 6.5 Returns, closure and credit note

| # | Who | Action | Result |
|---|---|---|---|
| 1 | Super Admin | Goods counted back at the godown. Order → **Delivery Reconciliation** → **Receive Rejected Return**: 2, **WRITTEN OFF** (damaged), reason | Return recorded; no stock change. (Had they been saleable: **RESTOCK** → P1 stock +2.) |
| 2 | Super Admin | **Close Remaining Quantity**: P1 × 2, reason "damaged, not replaced" | 2 bags permanently closed; now creditable. Nothing else changes. |
| 3 | Super Admin | **Credit note** card → **Issue credit note**: P1 × 2, reason | CN/…/00001 for **₹2,100.00** (₹2,000.00 + ₹50.00 + ₹50.00). Net receivable **₹8,400.00**. Invoice unchanged. |

*Alternative:* if Shop A wants the 2 bags later, use **Release Remaining for Re-planning** instead of closing; add the order to a new plan; dispatch; the driver delivers 2; the order becomes **Delivered** with the full ₹10,500.00 counted. No second invoice is created, and stock is taken again only if the goods had been restocked.

### 6.6 Payment and outstanding balance

| # | Who | Action | Payment status |
|---|---|---|---|
| 1 | E1 (after approval) | **Add payment** ₹5,000.00, Cash | **PARTIAL** — outstanding ₹5,500.00 before the credit note, ₹3,400.00 after it |
| 2 | Super Admin | **Add payment** ₹3,400.00, UPI, reference | **PAID** — outstanding ₹0.00 |

*If Shop A had paid ₹10,500.00 in advance:* after the credit note the order shows **REFUND DUE ₹2,100.00**. Pay the shop back by cash or bank, then **Record completed refund** with the voucher/UTR → **PAID**.

### 6.7 Checking outstanding balance and credit eligibility

* **Order level:** Order details → **Payment summary** (Balance) and the **Credit note** card (Outstanding, Refund due) show the same figure.
* **Shop level:** Payment / Collection Summary filtered by the retailer.
* **Credit eligibility:** only if Shop A has a **Credit limit** above ₹0. Then, at order entry, SADMS adds the new order to Shop A's current exposure (delivered value not yet paid, calculated order by order) and refuses the order if the total exceeds the limit ("Collect payment or raise the limit first"). An advance on one order never reduces what is owed on another order.

### 6.8 Beats, attendance, targets and incentives

Executives punch in and out daily; admins review **Attendance**. Beat changes go through a request. Incentives are calculated only from Delivered orders and only once you create an active scheme; targets need a decision (§5.19).

### 6.9 Daily and monthly reports

* **Daily:** Dashboard; **Orders** filtered by today (Pending and Packed counts); **Vehicle Plan Summary** for today's trips + Client Report Excel; **Payment / Collection Summary** filtered UNPAID/PARTIAL.
* **Monthly:** **Sales Reports** by Salesperson and by Product for the month (Excel); **Order Summary** Excel; **Incentives** for the month (once a scheme exists); attendance per executive.

---

## 7. Business rules in plain language

Technical references for each rule are in the [Technical guide](TECHNICAL_ARCHITECTURE_AND_MAINTENANCE.md) and the [Evidence Register](EVIDENCE_REGISTER.md).

**7.1 Order totals, units, tax, discounts and rounding (E07).** Each line = quantity × retailer price, minus any discount, plus GST at the product's rate (CGST+SGST within the state, IGST across states; "Prices include GST" products are split accordingly), plus cess if any. The order total is the exact sum of its lines to the paisa — **never rounded to the rupee**. Price, tax rate, product name and bag size are frozen on the order line; later product edits do not change existing orders. Weight and volume per line are calculated for trip capacity. (A discount field exists on order lines, but the New Order screen has no discount entry, so discounts are not in use.)

**7.2 Document numbering (E08).** Orders SO/, invoices INV/, credit notes CN/, vehicle plans VP/ — each followed by the financial year (April–March, e.g. 2026-27) and a 5-digit counter that restarts each financial year. Numbers are never reused. One invoice per order, created at dispatch.

**7.3 Payments (E15).** Only from Approved onward; only Cash, UPI, Cheque or Bank transfer; reference required for Cheque and Bank transfer; date not in the future; never more than the collectible amount; corrections by reversal only; a Retailer can never record one.

**7.4 Credit exposure (E17).** For each order of a shop: delivered value (capped at the net invoice) minus money retained on that order, never below zero; the shop's exposure is the sum. Once an order is invoiced, its delivered value is capped at the invoice total minus issued credit notes. Exposure is used only at order entry, and only when a credit limit is set. Currently no limits are set.

**7.5 Partial deliveries (E11).** Delivered + closed quantity can never exceed the ordered quantity. An order becomes Delivered automatically only when every item is fully delivered. Rejected quantity stays "remaining" until received back, closed, or re-planned. Stock is not touched at delivery.

**7.6 Returns vs credit notes vs refunds.** A **return** is about goods (stock), never money. A **closure** permanently ends what will not be delivered, and is the only thing that makes quantity creditable. A **credit note** reduces what the shop owes; it does not move stock and does not pay anyone. A **refund record** notes money you already paid back. **A credit note does not mean a refund has happened.**

**7.7 Overpayments.** The system refuses a payment larger than what is collectible. An excess can appear only later, when a credit note reduces the amount owed; the order then shows REFUND DUE.

**7.8 Stock (E09).** Stock on hand drops at **dispatch**; returns only with **Receive Rejected Return → RESTOCK**, with a permitted cancellation of a dispatched order, or with a manual stock movement. New orders check available stock (on hand minus Pending/Approved/Packed orders). Stock can never be negative.

**7.9 Duplicate protection.** Payments, refunds, credit notes, closures, returns and driver actions carry a unique key, so repeating the same submission does not save twice. **Order submission does not** — wait for the confirmation instead of pressing again.

**7.10 Editing issued documents.** Invoices and credit notes are never edited. Seller details are frozen per invoice and credit note. The Bill and Challan use current details.

**7.11 Deletion and reversal.** Master records are hidden, not erased. Orders are cancelled, not deleted. Payments are reversed; refunds are corrected; closures, returns and credit notes are permanent records.

**7.12 Who can see what.** Sales Executives: their own orders and payments. Retailers: their own shop. Drivers: their own trips in the app — **but testing confirmed that a driver's login can also read all orders, invoices, payments and sales reports through the system's data interface** (OBS-1). **Fixed on 2026-09-29:** drivers now receive "access denied" for all order, document, payment and report data outside the Driver Portal. Sign drivers out of lost phones by deactivating the driver. Super Admin: everything.

**7.13 Incentives and targets (E18).** Only Delivered orders earn; schemes add up; bag-based schemes use the bag size frozen on each order line. Target achievement is added when an order is Delivered.

---

## 8. Administration and daily operations checklists

### 8.1 First login and administrator setup
- [ ] Sign in as Super Admin; change the password; store it in a password manager (not on paper near the computer).
- [ ] **Company Settings**: enter legal name, GSTIN, PAN, address, city, PIN, confirm state 27; save; print one new Bill to check.
- [ ] Check **GST Rates**, **Units**, **Categories**, **Brands**.
- [ ] Complete **Bag size** or **Pieces per Bag** for the 13 active products that lack it.
- [ ] Review **Routes / Beats** and each executive's weekly schedule.
- [ ] Decide credit limits (leave 0 to keep the check off).
- [ ] Decide on incentive schemes and the Targets page (§5.19).

### 8.2 Staff onboarding
- [ ] Create the Sales Executive (10-digit mobile, unique employee code, initial password) or Driver (with login e-mail and initial password).
- [ ] Assign beats (executives) or add to vehicle plans (drivers).
- [ ] Give the initial password in person; the person must change it at first sign-in.
- [ ] Watch them punch in once (executives) or open **My Deliveries** (drivers).

### 8.3 Staff offboarding
- [ ] Untick **Account active** (executive) / **Active** (driver) on the last working day.
- [ ] Reassign their retailers (**Salesperson**) and beats to another executive.
- [ ] Remove them from any Draft or Planned vehicle plan.
- [ ] If they knew the Super Admin password, change it.

### 8.4 Daily review (office)
- [ ] **Orders** → Pending: decide rate requests, approve or cancel.
- [ ] Approved → pack; Packed → put on a vehicle plan.
- [ ] Dispatch today's plans.
- [ ] Follow up Failed/Skipped deliveries.
- [ ] Record payments received today.

### 8.5 End of day
- [ ] All drivers' trips for today → **Complete Plan**.
- [ ] Resolve returns brought back today (**Receive Rejected Return**).
- [ ] Remind executives to **Punch out**.
- [ ] Check the bell for anything unusual.

### 8.6 Weekly
- [ ] Payment / Collection Summary: UNPAID and PARTIAL follow-up.
- [ ] Vehicle Plans still **Dispatched** or **Planned** from earlier days → complete or cancel.
- [ ] Orders stuck in Dispatched / Out for Delivery → confirm delivery properly.
- [ ] Backup check (until automated monitoring is live): ask your developer for the date of the last successful off-site copy (see [ACCESS_BACKUP_AND_CONTINUITY.md](ACCESS_BACKUP_AND_CONTINUITY.md#3-backups-what-exists-and-its-status)).

### 8.7 Monthly
- [ ] Sales Reports by Salesperson and Product; Order Summary Excel; keep the files.
- [ ] Incentive calculation for the month (once a scheme exists).
- [ ] Attendance review (incomplete days).
- [ ] Review user list: deactivate anyone who has left.
- [ ] Monthly restore test of backups (with your developer) and SSL/domain/hosting renewal dates.

### 8.8 Correcting staff mistakes (supported procedures only)

| Mistake | Correct procedure |
|---|---|
| Wrong quantity or product on a **Pending** order | Cancel it (reason) and place a new order |
| Wrong price on a Pending order | Rate change request (executive) → approve/reject |
| Order approved by mistake | Cancel (before dispatch nothing moves) |
| Order dispatched by mistake, nothing delivered | Cancel with reason → stock returns (reverse any payment first) |
| Wrong payment amount | **Reverse** it, then **Add payment** with the right amount |
| Wrong refund record | **Correct** |
| Wrong stock count | Product → Add stock → **Adjustment** (+ or −) with remarks |
| Wrong return, closure or credit note | **Stop.** These are permanent. Contact the developer with the order number |
| Wrong retailer/product details | Edit the record (past orders keep their frozen values) |

**Never ask anyone to edit the database directly** to fix a routine mistake.

### 8.9 What you can do yourself vs what needs a developer

| You can do in the application | Needs technical support |
|---|---|
| All master data, staff, passwords of staff | Lost Super Admin password |
| Orders, trips, deliveries, returns, closures, credit notes, payments, refunds | Undoing a return, closure or credit note |
| Company details and logo | Printing the logo on documents; changing document layouts |
| Reports and exports | New reports or columns |
| Incentive schemes (in the Incentives screen) | Scheduling a targets job; changing how incentives are calculated |
| Deactivating users | Changing roles/permissions; new features |
| — | Deployments, backups, restores, SSL/DNS, server errors, database changes |

### 8.10 When to escalate to a developer
The site does not open for anyone; everyone gets errors; numbers look wrong on several orders; a backup alert arrives; a permanent record was entered wrongly; a security concern (lost phone with a signed-in admin, leaked password). Collect the evidence listed in §9.

---

## 9. Troubleshooting guide

"Confirmed" marks a behaviour verified in the code or data; everything else is a possible cause to check.

| Symptom | Possible causes | Safe client checks | Developer checks | Evidence to collect |
|---|---|---|---|---|
| Cannot sign in | Wrong password; 5 failed tries (15-min block, confirmed); account inactive; retailer portal switched off (confirmed); phone number stored in a different format | Wait 15 minutes; check the record is Active; admin resets password | `login_attempts`, user status, stored phone format | Login used (not password), time, exact message |
| Signed out unexpectedly (executive/retailer) | Same account signed in on another device (confirmed rule) | Ask who else uses the login | Refresh-token sessions | Time, both devices |
| "Access denied" or a menu missing | Role does not include that screen (confirmed) | Check the user's role in §2 | Route roles | Screen name, role |
| Products not visible when ordering | Product inactive or deleted; search in English for Devanagari names | Search by SKU; check **Active in catalogue** | — | Product SKU |
| "Only X … is available" | Stock is held by Pending/Approved/Packed orders (confirmed) | Check stock and open orders; add stock if truly received | Stock movements | Product, quantity |
| Order cannot be approved | Pending rate change request (confirmed) | Decide the rate request | — | Order number |
| Order not offered for a vehicle plan | Not Approved/Packed; already on another active plan; cancelled | Check status and whether it is on another plan | Eligible-orders query | Order and plan numbers |
| "Only PACKED orders can be dispatched" | An order on the plan is Approved but not Packed (confirmed) | Mark it Packed or remove it | — | Plan number |
| Invoice number missing in a report / Client Report | Order not yet dispatched (invoices exist only from dispatch, confirmed) | Check the order status | — | Order number |
| Outstanding amount looks wrong | Credit note or reversed payment not considered by the viewer; advance payment on a different order (never offsets another order, confirmed) | Compare **Payment summary** Balance with **Credit note** card Outstanding — they must match | `OrderFinancialPosition` for that order | Order number, figures seen |
| Driver cannot enter quantities / no buttons | Plan not Dispatched, or order already delivered/cancelled/closed (confirmed eligibility) | Check plan and order status | Driver portal response | Plan and order numbers, screenshot |
| Delivered quantity rejected | Delivered + closed would exceed ordered; rejection without reason (confirmed) | Re-count; give a reason | — | Quantities entered |
| Excel/CSV/PDF does not download | Pop-up blocker; phone storage; server error | Try a computer browser; allow downloads | Error log | Report name, filters, time |
| Photo/selfie upload fails | Larger than 5 MB; unreadable format; weak signal | Retake at lower resolution; retry on better signal | Upload errors in log | Phone model, time |
| Backup alert or no recent backup | Scheduled job not running; Google access expired; disk full | Tell the developer | Job logs, off-site ledger, Drive space | Alert e-mail/text |
| Site opens on one network but not another | Local DNS cache; a network or firewall blocking the site; the network's time/date wrong (certificate error) | Try mobile data vs Wi-Fi; restart router; check phone date/time | DNS records, certificate, hosting status | Network name, error text, time |
| Blank white page | A broken deployment (happened once, 2026-08-23) | Hard-refresh; try another browser | Asset check and rollback (technical guide §13) | Time, screenshot |

---

## 10. Screenshots still needed

To be captured during training with real accounts (blur customer names and phone numbers): Sign in; Change password; Dashboard (each role); New order (product card with bag size); Order details (all cards); Add payment dialog; Issue credit note dialog; Record completed refund dialog; Delivery Reconciliation card with the three actions; Vehicle plan (Draft, Planned, Dispatched); Driver trip and delivery form; Attendance punch-in; My Beat Today; Company Settings; Sales Reports; Payment / Collection Summary; Vehicle Plan Summary and Client Report.

---

## 11. Glossary

| Term | Meaning in SADMS |
|---|---|
| **Approved bill / Bill** | The order document (purchase order) printed from Order details. Not a tax invoice. |
| **Beat (Route)** | A set of shops a sales executive visits on a given weekday. |
| **Bag size** | KG per bag or pieces per bag of a product; used for display and bag-based incentives. |
| **Challan (delivery challan)** | A document that goes with the goods; printable from the order at any time. |
| **Closure / Closed with Shortfall** | A permanent record that part of an order will never be delivered. |
| **Collectible amount** | The most that can still be received on an order. |
| **Credit limit** | The maximum exposure allowed for a shop; 0 means no check. |
| **Credit exposure** | Delivered value not yet paid, calculated order by order. |
| **Credit note (CN)** | A document that reduces what a shop owes on an invoiced order, for closed quantity. It does not move stock or money. |
| **Dispatch** | The moment goods leave: stock is deducted and the tax invoice is created. |
| **Godown** | The warehouse/starting location of a trip. |
| **Invoice (tax invoice, INV)** | The GST document created once per order at dispatch; never edited. |
| **Net receivable** | Invoice total minus issued credit notes. |
| **Out for Delivery** | Status after dispatch while goods are on the way or partly delivered. |
| **Outstanding amount** | What is still owed on an order: net receivable minus money retained (never below 0). |
| **Partial delivery** | The shop accepted only some of the quantity; the rest is rejected or remaining. |
| **Payment status** | UNPAID, PARTIAL, PAID, REFUND DUE or CREDITED. |
| **POD (proof of delivery)** | Photo and signature captured by the driver. |
| **Rate change request** | A request to sell one order line at a different price, approved by the admin. |
| **Refund due / refund record** | Money owed back to a shop / a record that you already paid it. |
| **Release for re-planning** | Sending the remaining quantity of an order to a later trip. |
| **Return (Restock / Written off)** | Rejected goods received back: added to stock, or recorded as lost/damaged. |
| **Vehicle plan (VP)** | A trip: vehicle, driver, godown and the orders it carries. |
