# P29 — owner checks after deployment (signed in as Super Admin; look only, nothing is changed)

| # | Check | Expected |
|---|---|---|
| 1 | Menu → Performance | "Shop-wise Order Report" listed after Order Summary |
| 2 | Open it without choosing a shop, press Apply Filters | "Select a shop to generate the report." — nothing loads |
| 3 | Search a shop by part of its name or code | list shows name + code (+ owner); shops with the same name are told apart by code; inactive/deleted shops are marked |
| 4 | Choose a shop you know, This Month, All statuses → Apply | totals, status chips, quantity per unit, the date-basis note; order list oldest first, 25 per page |
| 5 | Compare one order (open it from the order number) | order total and lines (rates, GST) are the same as on the order screen |
| 6 | Last Month, then Month & Year for an earlier month | whole month shown; period label says "(complete month)" |
| 7 | Custom Range with To before From | message "The To date must be on or after the From date."; the shop stays selected |
| 8 | Download Summary — Excel, and Download Complete Details — Excel | files named `Shop_Order_Summary_…` / `Shop_Order_Details_…`; Summary figures = screen; Orders sheet rows = Total orders; Order Items sheet linked by Order No. |
| 9 | Print Summary | one A4 page with the same figures and notes |
| 10 | Retailers → row icon "View Orders Report" | the report opens with that shop selected, This Month |
| 11 | On a phone | each order is a card with status and total visible; Show items expands the lines |
| 12 | Sign in as a Sales Executive (if convenient) | no menu entry; `/shop-order-report` shows "Access denied" |

Record the results in `DEPLOYMENT_LOG.md` of this package.
