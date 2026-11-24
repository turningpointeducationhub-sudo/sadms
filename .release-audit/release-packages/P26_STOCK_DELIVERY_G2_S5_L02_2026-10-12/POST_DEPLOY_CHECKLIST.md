# P26 — checks still pending (signed-in; owner)

Status: **deployed and server-checked; behaviour not yet owner-verified.** Make no test orders, deliveries or stock
entries just to check.

1. Products → "Add stock" (open the form; no need to save): the types read "Damage / loss (stock out)" and "Return
   (stock in)". The hint reads "Positive adds stock, negative removes it. Purchase and Return must be positive,
   Damage / loss negative (e.g. -5); Adjustment either way."
2. The next genuine damage entry: enter it negative (e.g. -5). A positive Damage is now refused with a message under
   Quantity.
3. The next time a driver uses "Cancel Delivery" on a first trip: after "Complete Plan", the order's Delivery
   Reconciliation shows "Close Remaining Quantity" and "Release for Re-planning", and the chosen one works without
   pressing "Out for Delivery" first. The order is never cancelled by this.
4. If an order is ever cancelled while goods still show "pending return": Delivery Reconciliation shows the
   explanation instead of "Receive Rejected Return". The preflight found 0 such orders.
