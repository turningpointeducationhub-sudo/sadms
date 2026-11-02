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
server/            code and settings: keep this OUTSIDE public_html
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

## Put it online (Hostinger)

1. **Database:** in hPanel go to *Databases → MySQL Databases*, create a database and user, and note the name, user and password.
2. **Upload files** with the File Manager or FTP:
   - the **contents** of `public/` go into `public_html/`, or into the folder of the domain or subdomain you use for the shop
   - the `server/` folder goes **next to** that folder, not inside it. For example `~/domains/yourshop.com/public_html/` and `~/domains/yourshop.com/server/`. If it has to go somewhere else, set the environment variable `PTC_SERVER_DIR` to its path.
3. **Settings:** copy `server/config.example.php` to `server/config.php` and fill in:
   - the database details from step 1
   - `secret`: a long random string. Generate one with `php -r "echo bin2hex(random_bytes(32));"`
   - `otp.mode`: see "Login codes" below
   - `uploads_dir`: the full path to `public_html/uploads/products`
4. **Set up the database** over SSH (*hPanel → Advanced → SSH Access*):
   ```bash
   cd ~/domains/yourshop.com && php server/bin/setup.php --admin=owner --name="Your Name"
   ```
   It asks for a password for the admin login. Add `--no-sample` to start without the 22 starter products.
5. **HTTPS:** turn on SSL for the domain in hPanel. Login codes and passwords must only travel over https.
6. Open `https://yourshop.com/admin/`, log in, check *Settings*, and add your products.

Setup is safe to run again: it only adds what is missing. To add another admin later, run `php server/bin/setup.php --admin=name` again.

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
- **Products:** add or edit products, set price and MRP, upload a photo, change stock right in the list, hide or show products, and import or export CSV (open the export in Excel or Google Sheets, edit, import back).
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

## Not included yet

- **Online payment** in the app needs a payment gateway account (e.g. Razorpay). Until then customers pay cash or UPI when the order arrives.
- **SMS login codes** need an SMS provider account (see above).
- **A delivery partner app.** For now the admin assigns the partner and updates the status.
- **Phone apps** for the Play Store or App Store. The shop works in any phone browser, and customers can use "Add to Home screen".

## Tests

```bash
php server/tests/api_test.php
```
Runs about 70 checks against a temporary database: login codes, pricing, stock, slots, order privacy, status changes, admin lockout, product import and photo upload.

## Backups

All data is in the MySQL database, plus product photos in `public_html/uploads/`. Use Hostinger's automatic backups, or download a database export from phpMyAdmin regularly.
