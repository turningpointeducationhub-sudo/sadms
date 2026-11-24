# P34 — Sales Reports (/reports): separate filters, India-time periods, full CSV + Excel

**Status: PACKAGED AND REHEARSED LOCALLY, NOT DEPLOYED.** The owner must approve with the exact wording in §A first. It
also requires the deployed P28d + P29 + P29a + P29b + P32 + P30 + P33 and nothing newer (§1).

Owner request (2026-10-28): keep every "Group by" option on Performance → Sales Reports, and add separate searchable
multi-select filters (Retailer, Product, Category, Brand, Area, Route/Beat, Salesperson, Shop Type, State). Also add the
periods Today / Yesterday / This Week / This Month / Last Month / Custom, plus Apply, Reset and filter chips. The same filters
must drive the cards, chart, table, CSV and Excel. The request mentioned screenshots, but none were attached; the design
follows the existing SADMS page.

CA / Tally Export, Order Summary, and the legacy `/reports/sales` endpoint are **unchanged**. Order Summary still reads the
legacy endpoint.

**Revision 2 (2026-10-28, after the owner's label review; still not deployed).**
* Hindi/Marathi labels were applied exactly as the owner gave them. "Taxable" became "Taxable amount".
* The tax card measures the GST + cess saved on the lines of the eligible orders, **not** payments collected. It is
  renamed "Tax amount" (कर की राशि / कराची रक्कम); the calculation is unchanged.
* Group-by and measure-by phrases are now whole translated phrases (तारखेनुसार, महिन्यानुसार, विक्री रकमेनुसार …).
  Before, a suffix was glued onto the word, giving forms such as "तारीखनुसार".
* **Mixed units:** quantities in different units are never added anywhere, including Chart metric → Quantity (§3).
* The backend, frontend, tests, evidence, §2, §8 and §A were refreshed.

**Revision 3 (2026-10-28, simplified view controls; still not deployed; frontend only, backend files unchanged).**
* "Group by" is now **"Show report by"** (रिपोर्ट इसके अनुसार दिखाएँ / अहवाल यानुसार दाखवा).
* "Measure by" is now **"Chart metric"** (चार्ट का माप / चार्टचे माप).
* The defaults stay Retailer wise + Revenue.
* Help text under the controls: "Filters select the sales. These controls choose how the results are displayed."
  (Hindi and Marathi equivalents in `evidence/TRANSLATIONS_REVIEW.*`).
* **Unit** appears only when the chart metric is Quantity:
  * with one unit, that unit is used automatically and its name is shown in a read-only box;
  * with several units, a selector appears.
* The page subtitle now ends "then choose how to show the results".
* Filters, calculations, per-unit totals, permissions and both downloads are unchanged. The downloads' header block is
  in English and still labels these lines "Group by" and "Measure by". Changing that would change the backend.

## 0. How the report worked before P34, and what P34 keeps

| Rule | Before P34 (production P33) | P34 |
|---|---|---|
| Date field | `orders.order_date`: the order's creation instant, stored in UTC. The filter compared raw strings `'from 00:00:00'`..`'to 23:59:59'`, which gives **UTC days**, and it missed sub-second times after 23:59:59. The default "from" was computed in the browser and sent as UTC, so in India it started on the last day of the previous month | **Same field.** Days are now **India days** (Asia/Kolkata): `[from 00:00 IST, to+1 00:00 IST)`, half-open, so the whole To day is included. Date/week/month grouping also uses IST. P32's booking-date logic is **not** used |
| Statuses counted | APPROVED, PACKED, DISPATCHED, OUT_FOR_DELIVERY, DELIVERED (`OrderStatus::FULFILLED`). Not counted: pending, rejected, cancelled, or deleted orders | **Identical** (not P32's "all statuses") |
| Amount | `orders.total_amount` (saved at order time, after line discounts, GST and round-off) for order-level groupings. `order_items.line_total` for product/category/brand groupings or a product/category/brand filter | **Identical basis.** It is labelled on screen and in the files: "order totals" or "matching order lines only" |
| Discounts | Per line. `orders.discount_amount` = sum of the line discounts; `line_total` is already net | Unchanged: no new allocation needed |
| Round-off | Order-level `orders.round_off`. New orders are pinned at 0.00; some historical orders have a non-zero value | Included in order-total revenue. On the line basis it is **not** spread onto lines, so it is excluded, and the excluded amount is shown in a note under the cards and in the files |
| Returns / credit notes | Not deducted | Not deducted (unchanged, and stated in the report's footnote) |
| Salesperson | `orders.sales_executive_id`, saved on the order. An SE's own order is theirs. An order placed by admin or a retailer gets the retailer's assigned SE **at order time** (`OrderService::create`). Reassigning a shop later does not move history | **Identical** |
| Who can see it | Super Admin: the whole company. Salesperson: only their own orders. Other roles: nothing | **Identical**, enforced on the server for the report, **the filter option lists** and both downloads |
| Area, route, shop type, state, category, brand | The **current** retailer/product master (no historical snapshot exists) | Same, and stated as a limitation |

## 0a. Expected differences from the old report (all corrections)

Tool 1 prints these for every company on the live data, as INFO and read-only, so you know the size of each difference
before approving. Example output on the fictional data:

| Cause | What happens | Fictional data |
|---|---|---|
| India days instead of UTC days | An order placed 00:00–05:29 India time was shown on the **previous** date by the old report (its UTC date). At a month boundary it moved to the previous month. P34 shows it on its India date | 3 such orders since 1 Sep. September: old 2 orders / 997.50, P34 1 / 945.00. October to date: old 72 / 328,572.40, P34 73 / 328,624.90 |
| The last second of a UTC day | The old upper bound `23:59:59` missed orders at 23:59:59.xxx UTC (05:29:59 India time) | 0 |
| The old default "this month" | The page sent the browser's India month start as a UTC date (e.g. 30 Sep), so the default view included one extra day from the previous month | 2 orders / 997.50 added |
| Shops with two default addresses | The old queries joined every default address, so all of such a shop's orders counted twice (in every grouping and in the totals). P34 uses one address (the oldest default) | 1 shop, 2 orders, over-count 8,189.60 |
| Renamed products | The old report grouped by ID + name + code, so a renamed product split into two rows. P34 shows one row per product (current name) | totals unchanged |

For order-level groupings, on ranges not near India midnight, with no duplicate addresses, the figures equal the old
report (parity test, 9 groupings).

## 1. Required baseline: the deployed P28d + P29 + P29a + P29b + P32 + P30 + P33 (and nothing else)

This was confirmed on 2026-10-28 from `release-packages/DEPLOYMENT_LOG.md`, whose last entry is P33 deployed on
2026-10-26 at 19:51Z. `work/P34_sales_report_filters/tree` is a copy of `work/P33_ca_export_template_v4/tree`. Its 104 PHP
files equal P33's `EXPECTED_SRC_AFTER_P33.sha256`, and that baseline tree rebuilds the live frontend byte for byte
(fd701dcc). Tool 1 re-checks all of this freshly on the server.

| Item | Required live value |
|---|---|
| `src/` | the 104 PHP files of P33's after-list (here `backend/EXPECTED_PRODUCTION_SRC.sha256`) |
| `src/routes.php` | `05dd55a220d8fd9131d2c8bc98a00de50bc014cfdca79be9be86c3c1f9f18b81` (replaced) |
| `src/Domain/SalesReportService.php`, `src/Http/Controllers/SalesReportController.php` | absent (new) |
| `public_html/index.html` | P33 `fd701dccedf3e6a4ce0e104b7b25243a2c8ee4144367b89ea3294808f2f84de5` |
| `public_html/index.php` | P25 `52bb17d4…` (not touched) |
| `vendor/` phpoffice/phpspreadsheet | present (used for the Excel file; nothing in `vendor/` changes) |
| Release backups | none newer than P33's `pre_p33_20261026_195058Z` |
| Database | migration ledger 34. P34 adds **no** migration, **no** schema change, and **never writes** |

## 2. Contents (only these change)

| Part | What | sha256 |
|---|---|---|
| `src/Domain/SalesReportService.php` (new) | Read-only report engine: validation (422 on bad input), IST periods, 9 filters, 12 groupings, totals, chart, paging, filter option lists with server search and paging, company and salesperson scope | `78232093fdfdf7a0accb17462b73b5be684f0496d49fe5344db32374145927e4` |
| `src/Http/Controllers/SalesReportController.php` (new) | `report`, `options`, `exportCsv`, `exportXlsx`. Both files carry the date range, period, grouping, measure, filters, rules, every group and a total line. Cell values that look like formulas are neutralised | `a4b1a19b820b78761a4c00af2bd86ec6bec1309ab36d088a83de50471a9166a2` |
| `src/routes.php` | +1 `use`, +4 GET routes `/reports/sales-report`, `/options`, `/export.csv`, `/export.xlsx`, roles SUPER_ADMIN and SALES_EXECUTIVE (the roles the page already had). No existing route changed | `d128ec861acc964ee337abfe8469bfebd12741fe5c583693143056c2679334fc` (was `05dd55a2…`) |
| Frontend | build **`index.html` cc3f0626b5ff60cb921bbe14f4d345ba2ba7a42b0a1827e7c0c57c9a1679c901**, 85 files (70 new names from the normal Vite hash cascade, 0 clashes; `frontend/NEW_ASSETS.txt`). Changed: `ReportsPage.tsx` (rewritten), new `components/reports/ReportFilterPicker.tsx`, and 112 `sr.*` messages in en/hi/mr (`evidence/TRANSLATIONS_REVIEW.{md,csv}`) | `frontend/UPLOAD_FILES.sha256` |
| Migration, dependency, data, other controllers, CA export, Order Summary | **none** | — |

Diffs: `backend/patches/*.diff`, `frontend/src_patches/*.diff`. Baseline copy: `backend/baseline/src/routes.php`. Source
maps are kept in `frontend/sourcemaps_not_uploaded/` and are not uploaded.

## 3. Behaviour

* **Filters** (default "All"): Retailer (search by shop name, code or owner), Product (name or code), Category, Brand, Area,
  Route/Beat, Salesperson, Shop Type, State.
  * Each filter works alone. Values inside one filter are OR; different filters are AND.
  * Values are stored as IDs (shop type and state as codes), never names.
  * Option lists come from the server 50 at a time, with "Load more" and loading on scroll. Search runs on the server over
    the whole list, so there is no first-page limit.
  * Inactive and deleted records are listed and labelled, because their past sales still count. "Unassigned" exists where
    the field can be empty.
* **Periods** in IST: Today, Yesterday, This Week (Mon–Sun), This Month, Last Month, Custom (From/To).
  * Custom ranges are at most 5 years.
  * Invalid dates and From > To are refused, with a message.
* **Groupings** are unchanged, and switching them keeps the filters.
  * Week rows read "05 Oct 2026 – 11 Oct 2026". A week clipped by the range says so ("Only 01 Oct – 04 Oct 2026 in range").
  * Month rows read "October 2026". Time groupings are listed in chronological order.
* **Apply / Reset / chips.**
  * Filters and the period change only a draft until Apply. While a draft differs, a notice shows and both downloads are
    disabled, so new labels are never shown with old figures.
  * "Show report by" and "Chart metric" apply at once, and keep any unapplied draft.
  * Each chip removes one value. Reset returns to the defaults: This month, Show report by Retailer, Chart metric Revenue, no filters.
  * The applied state is kept in the URL, so it can be shared and survives a reload.
* **Incompatible selections** (for example a salesperson who never sold that product) give a clear "No sales match these
  filters" state. Selections are never silently dropped. Dependent lists that narrow each other are **not** implemented:
  every list shows all records in scope.
* **No double counting.** Order lines are first collapsed per order (and per item key) in a derived table. Order counts
  are `COUNT(DISTINCT)`, and a shop with two "default" addresses no longer doubles.
* **Quantity units.** `order_items.quantity` is in each line's own unit (`unit_code`: KG, LTR, PCS, BAG …). The units
  master has no conversion factors, so P34 never converts or adds quantities across units.
  * Each row, the Total line, the "Quantity by unit" card and both downloads show one figure per unit, e.g.
    "10 KG · 5 BAG", never "15". The files have one quantity column per unit.
  * **Chart metric → Quantity** needs a single unit. The Unit control appears only for Quantity. If the sales are in one unit, it is used automatically and shown read-only. If there are
    several, the page asks for a unit (`?unit=KG`) and shows no ranking or chart until one is chosen. The rows are then
    in name order, and the downloads say so in the "Measure by" line. Once a unit is chosen, the chart and ranking use
    only that unit and are titled "… by quantity (KG)".
  * The valid conversions that already existed are kept as their own measures: **Weight (KG)** and **Volume (L)** sum
    the `weight_kg` / `volume_ltr` saved on each line at order time (quantity × the product's weight/volume per unit).
* **Tax amount card** = sum of CGST + SGST + IGST + cess saved on the counted lines of the eligible orders (tax on
  sales, not tax collected in payments). Its note shows the taxable amount.
* **Exports.** Both files cover every group (not the page on screen), plus a header block (date range, period, group by,
  measure, filters with labels, rules, revenue basis, generation time in IST) and a Total line equal to the screen totals.
  * CSV is UTF-8 with BOM, so Marathi and Hindi open correctly in Excel.
  * Excel has one sheet, "Sales report", with number formats and a frozen header.
  * The old Excel button called a route that did not exist (404); it now works.
* **Layout.** Desktop shows an aligned filter panel. On phones the panel is collapsible, with Apply and Reset in a bar
  above the bottom navigation. Tested at 1440, 820, 390 and 360 px with no page-wide horizontal scroll. English, Hindi and
  Marathi are supported.

**Behaviour changes users may notice** (all are corrections):
* India day boundaries instead of UTC.
* The default "This month" now really starts on the 1st.
* Time rows are in date order.
* Each product is one row by ID (current name). Before, a renamed product split into two rows.
* A duplicate default address no longer doubles a shop.
* The Excel download works.

For order-level groupings and ranges that are not near India midnight, the figures equal the old report (parity test,
9 groupings).

## 4. Known limitations (not changed by P34)

* Area, route, shop type, state, category and brand come from today's master data. Moving a shop or product moves its
  history in these groupings. Salesperson does **not** move, because it is saved on the order.
* Returns and credit notes are not deducted. On the line basis, order round-off is excluded and its amount is shown.
* The Hindi and Marathi texts for the new labels are AI-assisted and **not reviewed by a native speaker**.
* There are no dependent (narrowing) filter lists, as described in §3.
* The real production data has not been compared. Tools 1, 3 and 5 do that read-only on the server for every company.

## 5. Install order and intermediate states

The backend goes in before the frontend. The order is **SalesReportService → SalesReportController → routes.php**:

* The two new files are referenced by nothing until routes.php, so installing them changes no behaviour.
* routes.php switches the four routes on in one atomic rename.
* While the P33 page is still live it uses the legacy `/reports/sales`, which is unchanged.
* The P34 page needs the new routes, so tool 4 refuses until tool 3 has run.

The rollback runs in reverse: P33 `index.html` first, then routes.php is restored, then the two files are removed.

## 6. Deployment (owner approval §A first), on the server, from the staged package

```
cd ~/release_staging/P34_SALES_REPORT_FILTERS_2026-10-28
bash tools/1_preflight_readonly.sh                 # PREFLIGHT: ALL PASS — fresh, read-only, incl. the PACKAGE's code run on live
                                                   #   data (staging copy). FAIL → stop (no backup, no rollback)
BK=$(bash tools/2_backup_before_release.sh)        # verified backup — prints the backup dir
bash tools/3_install_backend.sh "$BK"              # Service, Controller, routes.php; 9 routes 401 in 5 consecutive rounds
                                                   #   (≤ 180 s) + read-only functional check (else exit 6)
bash tools/4_install_frontend.sh                   # new assets, index.html last (refuses unless live index is P33's)
bash tools/5_post_deploy_server_check.sh "$BK"     # SERVER CHECK: ALL PASS — run once, never re-run to obtain a pass
```

* **Upload:** `COPYFILE_DISABLE=1 tar | ssh sadms-hostinger` (umask 077). Compare the archive's sha256, then run
  `sha256sum -c SHA256SUMS`.
* **Before any ssh:** get an all-clear from the other sessions (codex-crm-22, -f8, -81, -97, -cc).
* The tools set every installed file to mode 644. No tool uses process substitution (the host has no /dev/fd).

`tools/p34_check.php` runs the code on the server for every company, inside a READ ONLY transaction, over the last 90 IST
days. It compares the report with **independent SQL** written in the check itself (IN/EXISTS subqueries, not the
report's own query). The values tested are each filter's most-used values on the live data. There are exactly 11 checks
per company, and the check fails closed:
1. The default period is this India month.
2. Unfiltered orders, revenue, taxable and tax equal SQL (eligible statuses, not deleted, IST bounds, each order once).
3. In all 12 groupings, the rows add up to the totals, and the totals equal SQL.
4. **Each of the nine filters alone** (retailer, product, category, brand, area, route, salesperson, shop type, state),
   with one value: orders, revenue, taxable, tax and the revenue basis equal SQL, and the rows add up.
5. **Each of the nine filters with two values** (OR within a filter), plus "Unassigned" salesperson, equal SQL.
6. **Combined filters** (AND between filters) equal SQL and are never more than any single part. Groupings under them add
   up. The combinations tested:
   * salesperson + product;
   * area + brand;
   * retailer + category;
   * route + shop type + state;
   * salesperson + area;
   * all nine at once.
7. **Line-based totals**: with a product, category or brand filter, revenue, taxable and tax equal the matching lines only.
   They never exceed the whole orders, and the round-off excluded equals SQL. One retailer grouped by product equals the
   sum of that shop's lines.
8. **All nine option lists** equal SQL counts (inactive and deleted included, plus "Unassigned" where it applies).
9. **Downloads**: the shared CSV/Excel sheet has every group and names the applied filters, and its Total line equals the
   screen. Tested unfiltered and with salesperson + product.
10. **Salesperson permissions** (signed in as the busiest salesperson):
    * own orders only = SQL, unfiltered and with a product filter;
    * another salesperson's ID gives 0 orders, and their name is not revealed;
    * the salesperson list shows only themself;
    * the retailer list = the shops assigned to them or sold by them;
    * the download equals their screen.
11. Nothing was written.

Tool 1 runs the same checks with the **package's** files from a staging copy, before anything changes. It also prints,
as INFO, where the old report's figures differ on the live data (§0a). The owner's signed-in checks follow in
`POST_DEPLOY_CHECKLIST.md`.

## 7. Rollback: `tools/9_rollback.sh <backup dir>` returns exactly to the deployed P33

* **Preflight fails → STOP.** Nothing changed: no backup, no rollback.
* **A step fails after changes began →** run `bash tools/9_rollback.sh "$BK" --check` (read-only). Run
  `bash tools/9_rollback.sh "$BK"` only if the check passes.
  * The guard refuses (exit 7, nothing changed) if:
    * a release backup newer than this one exists;
    * a live `src/` file is neither the P33 nor the P34 version;
    * a P33 file is missing;
    * `routes.php` is neither 05dd55a2 nor P34's;
    * the live `index.html` is neither P33's nor P34's.
  * Never force a refused rollback. A partial P34 install is accepted.
* **What the rollback does:**
  * Restores P33 `index.html` and routes.php (05dd55a2), then removes the two new files.
  * Requires `src/` to equal the 104 P33 files, and waits for the existing routes to answer 401 three times in a row.
  * Then **moves its backup** to `~/sadms_release_backups/rolled_back/`, kept intact, so P33's own guarded rollback is
    not blocked.
* **Nothing else to undo:** no data, no settings, no migration. The new assets stay on the server, unreferenced.
* **Order once P34 is live:** P34 → P33 → P30 → P32 → P29b → P29a → P29 → P28d. P33's rollback refuses while P34's
  backup is the newest (rehearsed).

## 8. Verification (evidence in `evidence/`)

* **Backend:** `test_sales_report_filters.php` passed **43/43** on PHP 8.5 and on PHP 8.2.33. Logs: `_php85.log`,
  `_php82.log`. It runs on MariaDB 11.8.9 with ONLY_FULL_GROUP_BY, against fictional data with hand-worked figures. It
  covers:
  * each filter alone, several values, combinations and incompatible combinations;
  * all 12 groupings and the measures;
  * mixed-product orders, distinct counts and the duplicate default address;
  * IST boundaries at midnight, week, month and year;
  * empty results and invalid input (422);
  * inactive and deleted records;
  * salesperson scope and company isolation, including option lists and labels of other companies' IDs;
  * the 50/100 paging of option lists (120 shops);
  * CSV and Excel totals equal to the screen;
  * parity with the legacy endpoint;
  * mixed units (13a–13e): with KG, LTR, PCS and BAG lines there is no combined quantity anywhere. Measure by Quantity
    without a unit returns no ranking or chart; with KG it ranks by KG only (25 / 10 / 1). A single unit is chosen
    automatically. A September–October range keeps BAG 3 and KG 36 apart, while weight 113.4 comes from the saved line
    weights. CSV/Excel have per-unit columns and totals (36 KG / 2 LTR / 6 PCS). An over-long unit gives 422.
  * Also **43/43 on a production-state schema** (`test_sales_report_filters_current_schema.log`): 80 tables, with the
    column fingerprint equal to `sim_prod_p32`.
* **Regression** (untouched suites on the P34 tree): Order Summary 23/23, shop-order report 29/29, payment report 30/30.
* **`test_handover_safeguards.php`** (112 checks, including the route inventory that P34's new routes must satisfy). Run
  on isolated copies of both trees, with their own databases and server ports; the shared
  `sadms_handover_safeguards_test` was only read:
  * **On its old 61-table schema** (no-data copy `sadms_p34_handover_stale`): P33 and P34 fail **identically**, at setup,
    with `Table 'trip_return_expectations' doesn't exist`. The logs are byte-identical (`handover_p3{3,4}_stale_schema.log`).
  * **On a production-state schema** (`sadms_p34_handover_current`, from `sadms_p32_preview`, 80 tables, column
    fingerprint = `sim_prod_p32`): **P33 112/112, P34 112/112**. The logs are identical apart from random IDs
    (`handover_p3{3,4}_current_schema.log`).
  * The failure was therefore a stale test database, not P34.
* **Frontend:**
  * vitest: 98 files, **1109 passed** (1093 + 16 P34 tests: mixed units F9/F13, the Hindi/Marathi phrases F14, the simplified controls with defaults, help text, Unit only for Quantity and single-unit display F15, and their Hindi/Marathi wording F16);
  * `tsc --noEmit` clean;
  * production build (`VITE_API_URL=https://sadms.shop/api/v1`) gives cc3f0626;
  * the baseline tree rebuilds the live fd701dcc.
* **Browser** (Playwright, local preview with fictional data): **27/27 checks** in `browser_checks.log`, plus **31/31** in
  `browser_checks_units.log`, with screenshots in `evidence/screens/`. The second file covers:
  * the default controls ("Show report by" Retailer wise, "Chart metric" Revenue, help text, no Unit);
  * a single unit (KG) shown read-only and used automatically;
  * the choose-a-unit notice with KG/LTR/PCS;
  * the "Quantity by unit" card and table total listing each unit separately;
  * choosing KG giving "Top Retailer by quantity (KG)";
  * Marathi तारखेनुसार / प्रॉडक्टनुसार तपशील / कराची रक्कम, and Hindi प्रोडक्ट के अनुसार विवरण / कर की राशि;
  * the revised line-basis sentences, and the Hindi/Marathi control labels and help text;
  * no overflow on desktop or phone. They cover no horizontal overflow at 4 widths, the unapplied notice with downloads
  disabled, Apply and Reset reachable on a phone (not under the bottom bar), Hindi on a phone, and a salesperson seeing
  only themself.
* **Rehearsal** (`rehearsal_P34.log`: PHP 8.2 + MariaDB 11.8, no /dev/fd, own copy of the fictional DB, starting in the
  P33 state). Everything below behaved as intended:
  * refusals out of order;
  * 3 preflight STOPs: another frontend live, routes.php changed, a later backup;
  * deploy: preflight (package code on the data, 22/22 + the INFO differences), backup, backend (routes 404 → 401,
    22/22), frontend (70 added), server check ALL PASS;
  * P33's rollback refuses while P34 is live;
  * step 5 FAILs on each of:
    * an unreadable asset;
    * doubled revenue (checks 2–7);
    * the State filter wired to the wrong column (checks 4–6);
    * the salesperson scope removed (check 10: the salesperson saw 74 orders instead of their own 35);
    * the file hashes, in every tamper case;
  * all 3 rollback guards refuse;
  * the rollback restores `src/` exactly to P33 (fingerprint equal, `/reports/sales-report` → 404 again), and P33's guard
    allows again;
  * redeploy ALL PASS; 88 files at mode 644.

## A. Approval wording (the owner copies this exactly to authorise production)

> **I approve deployment of P34_SALES_REPORT_FILTERS_2026-10-28 (tools/_p34.sh sha256 7ca4259fd4c3d7c1fc365213c14f9f3cb6442b44ca9c60f4975a36dde634cf39, tools/p34_check.php sha256 0b42a94eb8bb3d380ccccadc5f98cd43aa3da3c330bc27335e0419d6c6f554ac) to sadms.shop on top of the deployed P28d + P29 + P29a + P29b + P32 + P30 + P33 state (src/ 104 files with routes.php 05dd55a220d8fd9131d2c8bc98a00de50bc014cfdca79be9be86c3c1f9f18b81, ledger 34, frontend index.html fd701dccedf3e6a4ce0e104b7b25243a2c8ee4144367b89ea3294808f2f84de5, and no later deployment), consisting of: the backend files (sha256, in this order) src/Domain/SalesReportService.php 78232093fdfdf7a0accb17462b73b5be684f0496d49fe5344db32374145927e4 (new); src/Http/Controllers/SalesReportController.php a4b1a19b820b78761a4c00af2bd86ec6bec1309ab36d088a83de50471a9166a2 (new); src/routes.php d128ec861acc964ee337abfe8469bfebd12741fe5c583693143056c2679334fc (replacing 05dd55a220d8fd9131d2c8bc98a00de50bc014cfdca79be9be86c3c1f9f18b81, adding only the four read-only /reports/sales-report routes for Super Admin and Salesperson); and the frontend build index.html sha256 cc3f0626b5ff60cb921bbe14f4d345ba2ba7a42b0a1827e7c0c57c9a1679c901 — the Sales Reports page with separate searchable multi-select filters (Retailer, Product, Category, Brand, Area, Route/Beat, Salesperson, Shop Type, State), India-time periods (Today, Yesterday, This Week, This Month, Last Month, Custom), Apply/Reset and filter chips, the same applied filters on the cards, chart, table, CSV and Excel, with the existing groupings, order date, eligible statuses, amounts and salesperson attribution kept, no migration, no new dependency, no data written, and no change to CA / Tally Export, Order Summary, the legacy /reports/sales endpoint, or P28d/P29/P29a/P29b/P32/P30/P33 behaviour. Step 1 must confirm, read-only and fresh, the deployed state above and pass the read-only check of the package code; if it fails, stop without backup or rollback. Step 2 must complete and verify the backup; every installed file must be mode 644; step 3's and step 5's read-only functional checks (11 per company: all nine filters alone and with two values, combined filters, line-based totals, option lists, downloads and salesperson permissions against independent SQL) must pass; step 5 must pass in full on its single run. If a step fails after changes began, run tools/9_rollback.sh --check first and roll back only if it passes; never force a refused rollback. Do not change coupgrade.com or the CRM.**
