# P32 — checks after deployment

Technical verification (tools/5, read-only) is not the owner's confirmation. Record each row in `DEPLOYMENT_LOG.md`; leave
anything not actually done marked **pending**. Every row is look-only — nothing is saved.

## A. Owner, signed in as Super Admin (desktop)

| # | Check | Expected |
|---|---|---|
| A1 | Dashboard: the existing eight cards | same figures and layout as before P32 (including "Today's sales") |
| A2 | Dashboard: the third row | "Today's Bookings" (count, "All sales personnel · All statuses") and "Today's Booking Amount" (₹, "Total booking value · All statuses"), before the charts |
| A3 | Click "Today's Bookings" | Orders list, banner "Booked on <today> (India time) · All sales personnel · All statuses"; Status "All statuses", Salesperson "All Salespersons"; banner count/amount = the two cards |
| A4 | In that list, compare with a known order you created yourself as admin today (if any) | it is **not** listed and not counted |
| A5 | A salesperson's order placed today that has since been approved / cancelled | listed, with that salesperson's name and its current status |
| A6 | Click "Today's Booking Amount"; then Clear | same list; Clear returns to the normal Orders list |

## B. Phone / tablet (owner)

| # | Check | Expected |
|---|---|---|
| B1 | Dashboard on a phone, scroll to the cards | the two cards stack one per row, nothing cut off |
| B2 | Tap a card | the Orders list with the banner; totals readable |

## C. After midnight IST (owner, any day)

| # | Check | Expected |
|---|---|---|
| C1 | Shortly after 00:00 IST | the cards show the new day's bookings (0 / ₹0.00 if none yet) |
