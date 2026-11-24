# P34 — checks after deployment

The technical verification (tool 5, read-only) is not the owner's confirmation. Record each row in `DEPLOYMENT_LOG.md`, and
leave anything not actually done marked **pending**. Everything below only reads data; downloads write nothing.

## A. Owner, signed in as Super Admin (desktop)

| # | Check | Expected |
|---|---|---|
| A1 | Performance → Sales Reports, no filters | This month (from the 1st, India time), Group by Retailer, Revenue; all 12 Group by options present |
| A2 | Compare with the old figures you know for last month (Group by Retailer or Salesperson) | the same totals, except orders placed between 00:00 and 05:30 India time on the first/last day, which now count on their India date |
| A3 | Retailer = one shop, This Month, Group by Product | only that shop's products; the revenue basis note says "matching order lines" |
| A4 | Product = one product alone, Group by Retailer | only that product's line amounts, not whole orders |
| A5 | Salesperson + Product + Custom dates, Group by Retailer; then switch Group by and Measure by | filters and dates stay; chips show them; figures change only with the grouping |
| A6 | Change a filter without Apply | "not applied yet" notice; CSV/Excel disabled; Apply updates everything; Reset returns to the defaults |
| A7 | Download CSV and Excel with filters | header block lists the date range, grouping, measure, filters; every group present; Total line = the cards |
| A8 | Group by Week and Month | week rows "dd Mon yyyy – dd Mon yyyy" (Monday–Sunday), months "October 2026", in date order |
| A9 | CA / Tally Export and Order Summary | unchanged |

## B. Salesperson phone

| # | Check | Expected |
|---|---|---|
| B1 | A salesperson opens Sales Reports on a phone | "Show filters" panel; Apply/Reset visible above the bottom bar; no sideways scrolling |
| B2 | Salesperson list / figures | only themself and their own orders; Retailer list = their shops |
| B3 | Hindi and Marathi | new labels readable; owner or a native speaker confirms the wording (AI-assisted, **pending** review) |
