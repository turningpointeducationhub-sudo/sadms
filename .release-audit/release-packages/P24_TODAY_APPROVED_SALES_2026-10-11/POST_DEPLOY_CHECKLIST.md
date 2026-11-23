# P24 — post-deployment checklist

Live since 2026-10-11 19:56:43 UTC (2026-10-12 01:26 IST): `DashboardController.php` 174bc0fa…, `index.html` 77d24c99….

Do these **one at a time**. Each user checks on **their own device**: Sales Executive and Driver accounts are single-device, so signing in elsewhere signs them out of their phone. **Create no test orders, approvals, payments or deliveries.**

| # | Check | Status |
|---|---|---|
| 1 | Signed-in web check, `tools/7_post_deploy_web_check.sh`, as Super Admin, on the owner's computer (read-only; expects `todayApproved: null` for admin) | **PENDING** (owner) |
| 2 | Sales Executive phone check (below), with genuine orders | **PENDING** |
| 3 | Admin, phone and desktop: Monthly sale, Approved Bills, trend, the three leaderboards and the status donut agree with the Orders list for this month (IST) | **PENDING** |
| 4 | A retailer login: "Spend this month" = that shop's approved orders this month | **PENDING** |

## Sales Executive phone check, with genuine orders

1. Before placing anything today, open **Dashboard**. The first card reads **Today's Approved Sales**, with "N orders · Orders placed today and approved by Admin." N counts only orders this executive placed today and the office has already approved.
2. Place the day's **real** orders as usual. They stay **Pending**, and the card does **not** change.
3. When the office approves some of them, keep the app open on Dashboard. Within about a minute the card shows that many orders, and the amount equals the sum of those orders' totals (compare with **Order History**, approved orders of today). If the app was in the background, the card updates on returning to it.
4. Packing, dispatch and delivery of those orders do **not** change the card; a rejected or cancelled order does not count.
5. Orders the office or the shop placed for this executive's shops do **not** appear here (they still appear in Monthly sale and Approved Bills, which are territory figures).
6. After midnight IST the card starts again at 0 for the new day; orders placed after midnight count on the new day.

If any figure disagrees, note the order numbers and the time (IST) and report them; do not create test orders.

## Known findings, kept for separate work (not part of P24)

1. Refresh: one unexplained missed update in local testing (MANIFEST §6). Expected: within about a minute in the foreground, or on returning to the app; no hard upper bound (no server push).
2. If an order's executive link is ever cleared (hard delete or direct DB edit), the card still credits its creator, but that executive cannot open the order (MANIFEST §2).
3. "Top sales executives" shows the whole tenant to every executive (existing design).
4. Order dates on screens print the UTC date: a 00:00–05:30 IST order shows the previous day (e.g. the retailer home's Recent orders).
5. `Clock::monthStart('±1 month')` still overflows for its other callers.
6. Target progress uses UTC `CURDATE()` for the current period; incentives unchanged.
7. Notification "New"/camelCase mismatch; live-stream reconnection.
8. `test_delivery6c.php` check 15 is sensitive to other traffic on the same database server.
9. Hero "KG delivered" is approved-or-later weight; the 320 px header is ~10 px too wide.
