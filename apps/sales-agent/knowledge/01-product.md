# SADMS: what it is and what it does (available today)

SADMS (Sales & Distribution Management System) is a web app for wholesale distribution
businesses: distributors, wholesalers and super stockists. It runs the whole daily cycle in one
place:

salesman takes the order on the phone -> office approves and packs -> office plans the vehicle
trip and dispatches (stock goes out, GST tax invoice is created) -> driver records the delivery
with photo and signature and collects payment -> office resolves short deliveries -> owner sees
reports.

## Basics
- Works in the browser on Android phones, iPhones, tablets and computers. Nothing to install
  from an app store; users can add it to the phone's home screen from the browser menu.
- Needs an internet connection (mobile data or Wi-Fi). There is no offline mode.
- Each customer business gets its own separate installation and database. Data is not shared
  with other distributors.
- In daily use at a wholesale distribution business in Maharashtra since August 2026. (Do not
  name the business or share its numbers.)
- App screens are in English. Product names and shop names can be stored in Marathi, Hindi
  (Devanagari) or English, product search works on those names, and PDFs print Devanagari
  correctly. Training and support are given in Marathi, Hindi or English.

## Roles (who logs in)
| Role | Who | What they can do |
| --- | --- | --- |
| Super Admin | Owner and office staff | Everything: masters, staff, approvals, vehicle plans, dispatch, payments, credit notes, reports, company settings |
| Sales Executive | Salesman | Punch in/out, see today's beat, place orders for assigned shops, request rate changes, add shops, record payments on own orders, see own orders and incentive |
| Driver | Delivery driver | See own assigned trips, navigate to shops, record full or partial delivery with photo and signature, mark failed or skipped stops, collect payment at the door |
| Retailer | Shop owner | A shop portal exists but is still being finalised and is not offered yet |

Office staff currently log in as Super Admin (full access). Separate limited office roles, such
as accounts-only, are not available yet.

## Field sales
- Attendance: punch-in and punch-out with a selfie and GPS location; optional daily self-target;
  the admin sees each salesman's history with photos and location links. Days left open are
  closed automatically as "Incomplete" every night.
- Beats (routes): a weekly beat schedule per salesman (which beat on which weekday); "My Beat
  Today" shows the day's shops; a salesman can request a same-day beat change, which the admin
  approves or rejects.
- Retailers (shops): shop name, owner, mobile, shop type, GSTIN, address, shop photo, GPS
  location, beat, assigned salesman, credit limit and credit days.

## Orders
- Salesmen (or the office) place orders on the phone: search products, see the price, available
  stock and bag size / pieces per bag / units per case, enter quantities and submit.
- Checks on submit: product active, minimum order quantity, enough available stock, shop active,
  and the shop's credit limit when one is set.
- Rate change request: a salesman can ask for a different price on an order line; the office
  approves or rejects it before the order can be approved.
- Order flow: Pending -> Approved -> Packed -> Dispatched -> Out for Delivery -> Delivered, or
  Cancelled with a reason. Order numbers run per financial year, e.g. SO/2026-27/00123.
- Stock: "available to sell" = stock on hand minus quantities on open orders. Stock reduces at
  dispatch. Stock-in entries (purchase, adjustment, damage/loss, return) keep a full history.
  Stock can never go negative.
- Products: SKU, name, unit, GST rate, HSN code, MRP, distributor price, retailer price, purchase
  price, prices with or without GST, weight, volume, units per case, bag size (KG) or pieces per
  bag, minimum order quantity, reorder level, product image.

## GST documents (PDF)
- Bill (order document), Delivery Challan, GST Tax Invoice and Credit Note.
- The tax invoice is created automatically at dispatch, numbered in sequence per financial year
  (e.g. INV/2026-27/00968), one invoice per order.
- GST per line: CGST + SGST within the state, IGST across states, cess where applicable; products
  priced with or without GST. Totals are exact to the paisa (no rounding to the rupee).
- An issued invoice never changes; corrections are made with a credit note. Each invoice keeps
  the seller and buyer details it was issued with.
- Seller details (legal name, GSTIN, PAN, address) are entered once in Company Settings.
- The company logo can be stored, but printing it on PDFs is still being added.

## Delivery and logistics
- Vehicles (capacity in KG and litres), drivers (each with their own login), godowns (the trip's
  starting point).
- Vehicle plans (trips): choose approved or packed orders, assign a vehicle and driver, see how
  full the vehicle is and a product loading summary, set the stop order, then dispatch. Dispatch
  takes stock out and creates the invoices in one step.
- Driver screen (My Deliveries): assigned trips, map navigation links to the godown and each
  shop, mark arrival, then Full delivery, Partial delivery (quantity delivered and rejected per
  item, with a reason) or Cancel delivery; delivery photo and customer signature as proof of
  delivery; Failed (with a reason such as shop closed) or Skip.
- Payment at the door: the driver records Cash, UPI (the app shows the business's own UPI QR code
  with the amount), Cheque, or Balance (pay later). Cheques are tracked until cleared or bounced.
- Short deliveries: the office can take rejected goods back into stock or write them off, close
  a quantity that will never be delivered, or send the remainder on a later trip, without a
  second invoice.
- Vehicle Plan Summary: trips by date with an Excel download and a per-trip client report.

## Payments and collections
- Payments recorded against each order: Cash, UPI, Cheque or Bank transfer (a reference is
  required for cheque and bank transfer). Protection against double entry and against
  collecting more than is due. Mistakes are corrected by reversing the payment, never by editing.
- Payment status on every order: Unpaid, Partial, Paid, Refund due, Credited.
- Payment / Collection Summary: balance and status per order; salesmen see only their own.
- Credit notes for quantity that will not be delivered; a refund register for money already
  returned to a shop outside the app.
- Credit limit per shop: when set, a new order is blocked if the shop's unpaid delivered value
  plus the new order would exceed the limit.
- SADMS records money; it does not move money. There is no payment gateway, and UPI payments are
  not verified with the bank.

## Incentives and targets
- Incentive schemes for salesmen: by target slabs, per KG, per unit, per revenue, threshold
  (e.g. a set number of KG in a month earns a fixed amount) or bag slabs; for all sales or one
  product, category or brand; daily, weekly, monthly, quarterly or yearly. Schemes can stack.
- Only delivered orders count towards incentives. Salesmen see "My Incentive" on their dashboard.

## Reports and exports
- Dashboards for the owner and for salesmen: sales, trend chart, top performers, target progress.
- Sales reports in 12 views (retailer, product, category, brand, area, route/beat, salesman, shop
  type, state, date, week, month) with orders, quantity, revenue, weight (KG) and volume;
  export to CSV and Excel.
- Order Summary with a detailed Excel; orders export to CSV and Excel.
- CA / Tally export: a 21-column sales register in Excel for the accountant, designed for import
  into Tally. Test imports with CAs are still being completed, so the team confirms it for the
  customer's own Tally setup.

## Security, data and reliability
- Role-based access: each role sees only its own work (salesmen see only their own orders and
  shops; drivers only their own trips).
- Salesmen can be logged in on one device at a time; repeated wrong passwords are blocked for 15
  minutes; staff must set a new password after an admin reset.
- Audit trail of important actions; in-app notification bell with live order updates.
- Daily automatic backups with an encrypted off-site copy; restores are tested.
- The customer's data stays theirs: it is exported to Excel on request.
- About 2,500 automated checks run before each software release.
