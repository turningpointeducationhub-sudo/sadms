# P22 + P23 — post-deployment checklist

Last updated 2026-10-08 ~03:55 UTC (09:25 IST).

**Release:** live since 2026-10-07 18:57:51 UTC. Live `index.html` is `cd58d40b…`, M11 is applied and the migration ledger has 30 entries.

**Already done (by me):**

- Server check: all PASS.
- Anonymous web checks: all PASS.
- No PHP errors since deployment: `~/.logs/error_log_sadms_shop` was last written 5 Oct 07:59 UTC.

Do these **one at a time**. Never run two scripts at once, because of the Hostinger database connection limit.

## Owner checks

| # | Check | Status |
|---|---|---|
| 1 | Signed-in web check, `tools/7_post_deploy_web_check.sh`, as Super Admin | **COMPLETED 2026-10-08** — owner ran it on their Mac: 14 passed, 0 failed (live build `cd58d40b`, login and assets, anonymous 401, orders / payment settings / CA profile / dashboard 200, Help enabled with 8 Admin buttons, UPI setup help from live data, test conversation deleted). Server corroboration (read-only): one `upi_help ok` usage row at 03:48 UTC, 0 conversations left, no PHP errors. |
| 2 | P21 signed-in check, `P21_RELEASE_2026-10-02/post_deploy_readonly_check.sh`, as Super Admin + the Driver | **PENDING** (owner). The quote/UPI step will say "not applicable" until a trip has something left to deliver (0 such trips on 7 Oct). |
| 3 | Business UPI details | **CONFIGURED** (both settings rows set, read-only check 7 Oct). **Verification PENDING:** see visual checks 3a–3c. |
| 4 | Admin, on a phone | **PENDING**: dashboard has no sideways scroll (P23); Help → Pending orders; Help → CA/Tally export → This month |
| 5 | Sales Executive, on **their own** phone (single-device role) | **PENDING**: Help → My pending orders; Help → My retailer balances → pick a shop |
| 6 | Driver, on **their own** phone | **PENDING**: Help → Remaining deliveries. On a real trip: open a delivery → choose Partial → type a quantity → Help → close → the quantity is still there. Do **not** save a delivery for testing. |
| 7 | 90-day assistant clean-up, as a daily hPanel cron job (proposed 20:30 UTC = 02:00 IST). Existing job logs seen in `~/.logs`: 18:45 ×2 (attendance + one more), 20:45 (coupgrade.com backup), 21:30 (SADMS backup), 22:2x, 23:30, 23:45 — none to be changed | **NOT YET SCHEDULED.** Retention is **not** automated until the job is saved in hPanel **and** its first scheduled run is verified in `~/.logs`. |

## Visual checks for UPI (no payment, no delivery)

- **3a.** Admin → **Company Settings** → **UPI payment details**: check the UPI ID and payee name, character by character.
- **3b.** At the next **real** delivery, the driver reaches the payment step, chooses **UPI** and enters the amount. The QR and payee name should appear. Nothing is saved until "Confirm".
- **3c.** Optionally, scan that QR with any UPI app. The app shows the payee name **before** you pay. Check it, then **cancel**. Do not pay.

## Known backend test limitations (unchanged; the suite is NOT fully passing)

On a fresh MariaDB 11.8 with PHP 8.2.33 (+ pdftotext): **77 / 78 files, 1,597 assertions.**

- **`test_ca_sales_export.php` — 1 assertion fails.** It belongs to the separate, **undeployed** GST rounding release, and passes with that release's code.
- **`test_delivery6d2.php` — one uncaptured failure in a single run, then 9/9 in 8 consecutive runs.** The likely cause is a timing-sensitive 7-day boundary check in unchanged code.
- **`test_document_history.php` and `test_invoice_timestamp_timezone.php` — PDF-text steps need `pdftotext`.** The timezone test also fails on the shared local test database because of leftover rows, and passes on a fresh one.
