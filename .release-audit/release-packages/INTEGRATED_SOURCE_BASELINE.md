# Integrated source baseline — shared tree `~/Downloads/sfa-oms` (2026-09-24)

**This is the current integrated source baseline.** The shared tree now contains BOTH the document-history
work (P9) and the VPS Client Report (P10), merged into one coherent, tested tree — verified together at
67 backend files / 1295 assertions / 0 failures and 68 frontend files / 835 tests / 0 failures (see
`EVIDENCE.md`). It supersedes any earlier snapshot either piece of work was taken from.

**Any second terminal, isolated worktree, or future session working against a copy of this repository must
diff against THIS baseline before touching any of the files below — never assume an older isolated snapshot
(including `~/Downloads/sfa-oms-wt-vps-client-report`'s own `baseline`/`feature` branches, both now
superseded) is current, and never copy an older isolated tree over these files.** Re-run the same
`git show <ref>:<file> | cmp - ~/Downloads/sfa-oms/<file>` (or plain `cmp`, outside git) check the source
branch's own `integration/README.md` already established as the correct pattern, against the hashes below,
before integrating anything further.

## 2026-09-26 — P11 refund register merged into this tree (local only, not deployed)

Files changed/added by P11 rev. 3 (hashes in `P11_refund_register/MANIFEST.md` / `SHA256SUMS`): `RefundService.php`,
`OrderFinancialPosition.php`, `RefundController.php`, `CreditNoteService.php`, `Capabilities.php`,
`RetailerExposure.php`, `PaymentService.php`, `PaymentReportController.php`, `OrderController.php`, `routes.php`
(local `c5aaa4d0…` = live + P11 + P4 + P5 + P6 patches), migration
`2026_09_25_refunds.sql`; frontend `types/refund.ts`, `types/creditNote.ts`, `RecordRefundDialog.tsx`,
`CorrectRefundDialog.tsx`, `CreditNoteSection.tsx`, `PaymentSection.tsx`. **`VehiclePlanSummaryController.php`
is untouched and still `86d40235d51b…`.** Local test DBs now carry M7 (`refunds`).

## ⚠ CURRENT `VehiclePlanSummaryController.php` BASELINE — 2026-09-25 (supersedes the controller hash below)

```
86d40235d51b14576d56a6214ff51d772208ad10994b761a34d945a313a2123a  apps/api-php/src/Http/Controllers/VehiclePlanSummaryController.php
```
Live on production since 2026-09-24T21:05:35Z and in this shared tree (see `DEPLOYMENT_LOG.md`, "MAIN EXPORT
'ORDER DETAILS' FIXES"). Lineage: P3 `c019b771…` → P10 `9d2c0cf2…` → layout change `c7729b92…` (2026-09-24,
never recorded in this file) → export fixes `86d40235…`. **Every older copy is superseded — never deploy P3's or
P10's packaged controller, or the `c7729b92…` file, over it.** The controller hash in the table below is
historical. Other hashes below are unaffected by this change. **Tests synchronized 2026-09-25 (local only):** the
reviewed `tests.patch` is applied to the shared tree — `test_vehicle_plan_summary.php` `c7b20c54855f…`,
`test_vehicle_plan_summary_xlsx_roundtrip.php` `de3edd2c518e…`, `test_vehicle_plan_summary_planned_trip.php`
`b5eadf17f307…`, `test_vehicle_plan_summary_combined_export.php` `b26880c788ba…`; the five VPS suites pass
84/84 (20 + 14 + 17 + 21 + 12) on an isolated MariaDB 11.8. The summary worksheet's text dates and header-only
AutoFilter remain a separate, open follow-up.

## File hashes (sha256), as integrated 2026-09-24

### VPS Client Report (P10)
```
9d2c0cf2a5a880f2ea654b7375537390b733f1371285b395329cfc17e5ca5a7b  apps/api-php/src/Http/Controllers/VehiclePlanSummaryController.php
5bbe66fc02f83f66e9f587046e08af086c052edb1703664878cf59af65924863  apps/api-php/src/routes.php
37359f66c42bd756cb73ecfb79a8255db0db51cc7f4b13016bf3e0ef750f09cf  apps/web/src/pages/VehiclePlanSummaryPage.tsx
bf7f1e83dc50690ec495d0cb1f753b78f584944199f0178d95c0fbf2cb9816af  apps/web/src/components/vehiclePlans/VehiclePlanOrderDetails.tsx
6ebd5b6b761f4e4b5a735422b7abc24919778d3717b37d30c6704ebe5725be65  apps/api-php/test_vehicle_plan_summary_client_report.php
8b06e179cd18243e9ead906003f53c16008c5bf6e287de66fd4dbd309999764f  apps/web/test/VehiclePlanSummaryPage.orderDetails.test.tsx
```
Source: isolated repo `~/Downloads/sfa-oms-wt-vps-client-report`, `feature/vps-client-report`
`a23c3efdfa1873a470c0ff30facfa86392aaa01b`, against that branch's own `baseline`
`fe591199607b0b9548693eaee8a1d19359bb4e05`. `routes.php`'s hash above is the CUMULATIVE file (baseline +
this report's 3-line patch), not the isolated repo's own copy of just those 3 lines — the isolated repo's
`baseline` branch predates this integration and must not be treated as current.

### Document history (P9), preserved through this integration — unchanged, re-confirmed present
```
58ba3603bcc377e9e3253e6552de8f071fc583008fbf6d0cc82f7c34312e454f  apps/api-php/src/Domain/DocumentSellerSnapshot.php
d753e90d8422cd3fdeda3b5faf569542a5492dce707011bfcd68fedfaa5bcf4c  apps/api-php/src/Domain/DocumentBuilder.php
425f61d6c51baba2710e546d2fb2deac70bcc78332bc6e32d8d7690589f1181b  apps/api-php/src/Http/Controllers/CompanyController.php
54181c4f7b6c5e142ae9f281419c0b26b5d897414febe7d16c7015564706e05a  apps/web/src/pages/CompanySettingsPage.tsx
```
These match `P9_document_history/SHA256SUMS`'s own recorded hashes for the two backend files exactly
(re-verified 2026-09-24, direct `diff`, no drift). `CompanySettingsPage.tsx` is frontend source, not
individually hashed in P9's own package (P9 ships a full `dist` build instead), but its content is
confirmed unchanged by this integration.

## What this does NOT cover

This record is source-tree provenance only — it is not a production statement. No production operations
were performed to produce it; current production state was not reverified, and the recorded production
baseline elsewhere in this directory (`src/` 67 files, `routes.php` sha `f3b5dbf8…`, live `index.html` =
7G4) is from a previous read-only verification, not this session.
