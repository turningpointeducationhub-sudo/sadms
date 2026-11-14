# Parshwa Trading Company: home delivery app

An online shop for households, plus an admin panel to run it.

- **Shop** (`/`): customers browse products, add them to a cart, log in with their mobile number and a 6-digit code, choose a delivery time and track the order.
- **Admin panel** (`/admin/`): see and handle orders, manage products, prices, stock, photos and categories, view customers, and change charges and delivery times.

It is **completely separate from SADMS**, with its own database, products, prices, customers and orders. It only lives in this repository as a standalone folder and shares nothing with SADMS.

Built with plain PHP 8.2+ and MySQL/MariaDB, which standard shared hosting such as Hostinger runs, with plain HTML/CSS/JavaScript in the browser. There is no build step and nothing to install with npm or Composer.

## What's where

```
public/            the website: upload this to public_html
  index.html, app.js, styles.css    the shop
  admin/                            the admin panel
  api/                              the API entry point (index.php + .htaccess)
  uploads/                          product photos (created by setup)
server/            code and settings ("parshwa-server" on the host): keep OUTSIDE public_html
  config.example.php                copy to config.php and fill in
  bin/setup.php                     creates the database tables and the first admin login
  src/                              API code
  seed/catalog.json                 the 22 starter products
  tests/api_test.php                automatic tests
```

## Try it on your computer

You need PHP 8.2 or newer (on a Mac: `brew install php`).

1. Create `server/config.php` for local testing:
   ```php
   <?php
   return [
       'db' => ['driver' => 'sqlite', 'path' => __DIR__ . '/data/parshwa.sqlite'],
       'secret' => 'any-long-random-text-for-testing-only',
       'timezone' => 'Asia/Kolkata',
       'otp' => ['mode' => 'dev'],   // shows the login code on screen
       'uploads_dir' => dirname(__DIR__) . '/public/uploads/products',
       'uploads_url' => '/uploads/products',
   ];
   ```
2. Set up the database and an admin login:
   ```bash
   php server/bin/setup.php --admin=owner
   ```
3. Start it:
   ```bash
   php -S localhost:8080 -t public server/dev-router.php
   ```
4. Open http://localhost:8080 for the shop and http://localhost:8080/admin/ for the admin panel.

## Put it online (shared hosting / Hostinger)

1. Build the upload package (or use one you were sent):
   ```bash
   bash build-package.sh        # -> dist/parshwa-upload-YYYYMMDD.zip
   ```
2. Follow **[INSTALL.txt](INSTALL.txt)**: set PHP 8.2+, create a MySQL database, upload `public_html/` and `parshwa-server/`, fill in `parshwa-server/config.php`, and run the setup command once (over SSH, or with a one-time cron job if your plan has no SSH).

The `parshwa-server` folder must sit next to `public_html`, not inside it. The API finds it automatically there or one level higher; otherwise set the `PTC_SERVER_DIR` environment variable. Photos go to `public_html/uploads/products` automatically.

Tested on Apache with `.htaccess` (as on Hostinger's LiteSpeed) with MariaDB 10.11, and on PHP's built-in server with SQLite.

## Login codes (OTP)

Customers log in with their mobile number and a 6-digit code. Set `otp.mode` in `server/config.php`:

| Mode | What happens | Use it for |
|---|---|---|
| `dev` | the code is shown on screen | testing on your computer only. **Never use this online**: anyone could log in as anyone. |
| `log` | the code is written to `server/data/otp.log` | trying the live site before SMS is set up. You read the code from the file. |
| `sms` | the code is sent by SMS | the real shop |

For `sms`, sign up with an Indian SMS provider that supports OTP messages (for example Fast2SMS or MSG91; DLT registration is needed for SMS in India). Put their send-message URL in `otp.sms_url`, using `{phone}` and `{code}` where the number and code go.

Limits: 5 codes per number per hour and 5 wrong tries per code. Codes expire after 10 minutes.

## Running the shop (admin panel)

- **Dashboard:** today's orders and sales, orders waiting to be handled, today's deliveries, low stock, and a switch to open or close the shop.
- **Orders:** new orders show first. Open one to see the items, address (with a Google Maps link), phone and note. Move it along: **Accept → Mark packed → Send out for delivery → Mark delivered**. Enter the delivery partner's name and phone (the customer sees this) and private notes. Marking an order delivered also marks it paid. Cancelling asks for a reason, which the customer sees, and puts the stock back. Print a packing slip from the order.
- **New-order alert:** while the admin panel is open it checks every 20 seconds, beeps and shows a count when a new order arrives.
- **Products:** add or edit products, set price and MRP, upload a photo, change stock right in the list, and import or export CSV (open the export in Excel or Google Sheets, edit, import back). **Bulk photos:** name each photo after the product code (e.g. `DAIR-0004.jpg`) and select them all at once; each is matched to its product and big phone photos are shrunk automatically. Tick products to hide, show or **delete** several at once. Products that have been ordered can only be hidden, so order history stays correct.
- **Categories:** add, rename, reorder, hide or delete categories.
- **Customers:** order count and spend per customer; block a customer if needed.
- **Settings:** company name, tagline, support phone, a message shown at the top of the shop, charges (free delivery from, delivery, handling, small cart, minimum order, tip amounts), delivery hours, slot length, notice time, days ahead, orders per slot, and payment methods. Also where you change your password.

### Defaults

| | |
|---|---|
| Delivery times | 2-hour slots from 8 AM to 10 PM every day, at least 1 hour ahead, up to 3 days ahead, 20 orders per slot |
| Charges | delivery ₹30 (free from ₹199), handling ₹4, small cart ₹20 below ₹99, no minimum order |
| Tips | ₹20 / ₹30 / ₹50, optional |
| Payment | cash on delivery and UPI on delivery |

## How it keeps things correct

- **Prices and charges are worked out on the server.** The app shows a preview, but the order always uses the database prices and settings, whatever the phone sends.
- **Stock** is taken when an order is placed and put back if it is cancelled. Two customers cannot both buy the last item.
- **Delivery slots** stop taking orders when they reach the per-slot limit.
- Orders keep a copy of each item's name and price at the time of ordering, so later price changes don't alter old orders.
- Customers only ever see their own orders and addresses. Admin pages need an admin login, which locks for 15 minutes after 5 wrong passwords.

## Stock, brands & units, delivery areas, SADMS sync (admin)

- **Stock**: current stock and its value, **+ Receive** (with supplier invoice number), **− Damage**, **Count** (set the exact quantity) and a **History** of every change. Orders, cancellations, product edits and SADMS syncs are recorded automatically.
- **Brands & units**: managed lists. The product form offers the brands, and pack size is a number plus a unit (e.g. 750 g). Renaming a brand renames it on its products.
- **Delivery areas**: areas with PIN codes and an optional delivery charge and minimum order each. When switched on, customers enter a PIN code with their address and are told straight away whether you deliver there. Orders from other PIN codes are refused.
- **Re-sync from SADMS** (Settings, Owner): preview, then apply. Adds new SADMS products with photos, fills missing photos, and updates the ticked fields (default: stock, HSN, GST). It never removes anything, and SADMS is only read. Needs `'sadms' => ['env' => '/path/to/sadms/.env', 'public' => '/path/to/sadms/public_html']` in `config.php`.

## Staff, delivery and collections (admin)

- **Staff** (Owner only): add logins with a role. **Owner**: everything. **Manager**: orders, products, customers, collections, activity. **Packer**: accept and pack orders, picking list. **Delivery partner**: only their own deliveries. Switching a login off logs it out at once. The shop always keeps at least one active owner.
- **Delivery partner app**: partners log in at `/admin/` on their phone and see **My deliveries**: call the customer, open the map, **Start delivery**, **Delivered**, choosing whether the customer paid cash or UPI.
- **Orders**: tick several orders to **Accept**, **Mark packed** or **Send out** with a partner. Each order has **Assign partner** and a printable **GST invoice** (HSN, GST rate, CGST/SGST; prices include GST). Company address, GSTIN and invoice note are set in Settings.
- **Picking list**: everything to pack for a delivery date and time slot, totalled across orders, printable.
- **Collections**: cash and UPI collected per partner per day, **Cash received** when a partner hands over cash, UPI payments to verify, refunds to give.
- **Activity log**: who changed what and when (orders, prices, stock, staff, settings, cash).
- Products have **HSN** and **GST rate**. `import-sadms.php` copies both from SADMS.

## Reports, charts and customer details (admin)

- **Dashboard** (Owner, Manager): sales for the last 30 days, orders by hour of the day and the top products. Hover or tap a bar for its numbers; **Show as table** lists them.
- **Reports** (Owner, Manager): pick Today, Last 7 days, This month, This financial year or any dates, and count all orders except cancelled or delivered orders only. Shows sales by day (by month for long ranges), best-selling products, categories, payments (cash or UPI at the door, UPI online, not collected yet), a **GST summary** by rate and an **HSN summary** for GST returns. Each part has a **CSV** button, and **Download full report** saves everything in one CSV that opens in Excel. GST is worked out the same way as on invoices: item prices include GST, and delivery fees and tips are left out.
- **Customer page**: click a customer to see their orders, total spent, average order, addresses (with map), what they usually buy, and a **private note** only staff can see. Call, WhatsApp or block them from there.

## Coupons, offers and home banners (admin)

- **Coupons & offers** (Owner, Manager): make a code such as `WELCOME50`. Types: percent off (with an optional maximum), flat ₹ off, or free delivery. Optional: minimum order, start and end dates, total uses, uses per customer, first order only, and whether it shows in the app's offer list (switch off for a secret code). Customers apply one coupon per order at checkout, or tap one in **Offers for you** on the home page. The server checks every rule again when the order is placed. A cancelled order gives the coupon back. A coupon that has been used can be switched off but not deleted or renamed.
- The discount shows on the bill, the order, the admin order and the **GST invoice**. A goods discount lowers each line's taxable value in proportion, so GST is right; a free-delivery coupon only removes the delivery charge. **Reports** list coupon discounts and a **Coupons used** table.
- **Home banners** (Owner, Manager): wide photos (about 1200 × 500) with an optional title, sliding across the top of the shop's home page. Each can open a category, a product, a search or the offers page, and can have show-from/until dates and an order.

## Phone apps (Google Play and App Store)

The customer shop is also packaged as Android and iPhone apps in `mobile/` (Capacitor). Start with
**`mobile/MOBILE.md`** (step by step on a Mac) and **`mobile/STORE-LISTING.md`** (every store text and answer).
What the stores require is built in:

- **Delete my account** in Profile (type DELETE). Profile data is removed; order records stay for GST.
- **Privacy policy, terms and delete-account pages** (`/privacy.html`, `/terms.html`, `/delete-account.html`), filled from Settings.
- **Reviewer login:** Admin → Settings → *Phone apps*: one test number with a fixed code, so store reviewers can log in.
- **Push notifications** for every order and return status change, sent through Firebase once
  `'fcm' => ['service_account' => …]` is in `config.php`; Settings shows whether it is connected.
- The API accepts calls from the apps (CORS for `capacitor://localhost` and `https://localhost`).

## Animations (shop)

Built in, no libraries (`public/fx.js` + `styles.css`): product cards and category tiles rise in as you scroll; product photos tilt in 3D with a light shine under the finger or mouse, and float in the product window; discount badges shine; the product photo flies into the cart and the cart bounces; confetti and a counting "you save ₹X" when a coupon is applied; a small celebration when free delivery is unlocked; a full-screen "Order placed!" tick with confetti; the delivery scooter rides along the route while the order is out, and confetti when it is delivered. Phones set to "reduce motion" get none of it.

## Delivery routes and returns (admin + partner app)

- **Which stop first:** set the **shop location** in Settings (or tap "Use my current location" while standing in the shop). Each partner's stops are put in order: earlier time slots first, then within a slot the shortest way from the shop (nearest stop next, then improved). The partner's **My deliveries** shows numbered stops with the distance from the last one, and **Open whole route in Google Maps** starts turn-by-turn navigation from where the van is (10 stops per link). Stops without a map pin go last. No paid Maps API is used; distances are straight-line, so roads may be a little longer.
- **Delivery routes** page (Owner, Manager): every partner's stops for a day; move stops with ↑ ↓ (the partner sees the new order), or go **Back to shortest**. Customers see "N deliveries before yours" while their order is out.
- **Returns at the door:** the partner taps **Items handed back**, picks the items and a reason; the amount to collect goes down at once. **Customer refused** cancels the whole order and puts the items back into stock.
- **Returns after delivery:** customers tap **Return items** on the order page within the return window (Settings, default 2 days). The shop approves it (a partner picks it up, or the customer brings it) or rejects it with a reason. When the goods are back, **Complete return**: each item goes back to stock or is marked damaged, and the refund (cash, UPI with reference, or deducted at the door) is recorded. A printable **GST credit note** is made for each completed return. A shop can also **Create return** from a delivered order when a customer calls.
- Refunds can never exceed what the customer paid; a coupon's share of a returned item is not refunded. **Reports** show returns, refunds and net sales, and the GST and HSN summaries take credit notes off.

## Pay online with UPI (QR)

Turn it on in **Admin → Settings → Payment**: tick "Pay online with UPI (QR)", enter the company UPI ID (e.g. `yourname@okicici`) and the name shown in UPI apps. Customers then see **Pay now with UPI** at checkout. After ordering they get a QR code for the exact amount (any UPI app can scan it) and, on phones, an **Open UPI app** button. They enter the UPI reference (UTR) after paying. The order shows **To verify** in the admin panel. Check the UTR in the bank app, then tick **Payment received**. There is no automatic confirmation without a payment gateway (Razorpay etc.). The QR code is made in the browser with the MIT-licensed `qrcode-generator` (public/vendor/qrcode.js).

## Not included yet

- **Automatic payment confirmation** needs a payment gateway account (e.g. Razorpay). Until then UPI payments are checked by hand (see above).
- **SMS login codes** need an SMS provider account (see above).
- **Phone apps** for the Play Store or App Store. The shop works in any phone browser, and customers can use "Add to Home screen".

## Tests

```bash
php server/tests/api_test.php                                     # SQLite
PTC_TEST_MYSQL="localhost;test_db;user;pass" php server/tests/api_test.php   # MySQL/MariaDB (empties test_db!)
```
Runs about 270 checks against a temporary database: login codes, pricing, stock, slots, order privacy, status changes, staff roles, collections, GST invoices, reports, customer details, coupons, banners, delivery routes, returns and credit notes, admin lockout, product import and photo upload.

## Backups

All data is in the MySQL database, plus product photos in `public_html/uploads/`. Use Hostinger's automatic backups, or download a database export from phpMyAdmin regularly.

## Copy products from SADMS

`server/bin/import-sadms.php` copies the SADMS catalogue into this shop: names, rates (SADMS retailer rate becomes the shop price), MRP, categories (the part before "/", e.g. "Pulses / Dal" becomes "Pulses"), brands, pack sizes, descriptions (as the product note), stock and the real product photos. SADMS is only read: its database is opened read-only and photos are copied, never moved.

```bash
php parshwa-server/bin/import-sadms.php --sadms-env=PATH/TO/SADMS/.env --sadms-public=PATH/TO/SADMS/public_html --dry-run
php parshwa-server/bin/import-sadms.php --sadms-env=... --sadms-public=... --replace --wipe-orders
```
`--dry-run` only shows what would happen. `--replace` removes the shop's sample products and categories. `--wipe-orders` deletes the shop's test orders and ratings first. Running it again updates the products, so it can be used to re-sync.
