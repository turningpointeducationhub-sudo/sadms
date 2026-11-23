# P44 — signed-in checks (owner, after the server check passes)
A. As a Sales Executive (a real one, on a phone if possible)
1. Dashboard shows **Today's Bookings** and **Today's Booking Amount** after the existing cards; the layout fits the screen with no sideways scroll (try English, हिंदी, मराठी via Language).
2. Place one test order for a shop → back on the dashboard the count is up by 1 and the amount by that order's total. Tap "Place order" twice quickly: still only +1.
3. These cards count **bookings** (every status, including cancelled and rejected, at booking time) — not delivered sales and not payments collected. Compare with Orders history: today's orders **you** placed (any status) add up to the card. An order an Admin entered for your shop is not in your card.
4. Airplane mode, then refresh: an error line and "—", not ₹0.00. Reconnect and refresh: the figures return.
B. As Super Admin
5. Admin dashboard cards unchanged (All sales personnel · All statuses, links open the Orders list). Today's Admin figure = the sum of each executive's own card.
If any check fails: do not repair forward — run `tools/9_rollback.sh <backup> --check`, then the rollback.
