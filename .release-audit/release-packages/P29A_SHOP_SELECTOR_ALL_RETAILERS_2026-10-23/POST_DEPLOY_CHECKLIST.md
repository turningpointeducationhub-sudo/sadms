# P29a — owner checks after deployment (signed in as Super Admin; look only, nothing is changed)

| # | Check | Expected |
|---|---|---|
| 1 | Shop-wise Order Report → click the Shop box | list opens alphabetically; footer "Showing 50 of 1,280 retailers" (or the current total) |
| 2 | Load more, then scroll to the bottom of the list | count grows (100, 150, …); the list never stops without saying how many remain |
| 3 | Type part of a shop name that sorts late in the alphabet | found although it was not on the first page; footer "Showing N of N shops matching …" |
| 4 | Type a retailer code; then an owner's name | the shop is found each way |
| 5 | Search a shop name used by more than one shop | each row shows a different code (and owner where recorded) |
| 6 | An inactive or deleted shop (if any) | marked Inactive / Deleted |
| 7 | Choose a shop, open the list again and search something else | "Selected: …" stays at the top; closing without choosing keeps the shop |
| 8 | Apply a report, then change Status without Apply | amber "Filters changed — not applied yet" naming the filters the report still uses; Apply clears it |
| 9 | With the notice showing, download an Excel | the file matches the report on screen (the applied filters) |
| 10 | A shop with no orders in the period | still selectable; the report shows the empty state |
| 11 | On a phone | the list scrolls without closing; rows are easy to tap |
| 12 | Report figures and both Excel downloads for a known shop | the same as before P29a |

Record the results in this package's `DEPLOYMENT_LOG.md`; leave unperformed checks marked pending.
