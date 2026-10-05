# DEPLOYED 2026-10-04 (UTC) — owner-authorised — CA test import pending

_Original packaging status: technical verification complete — CA test import pending — deployment not authorised. On 2026-10-04 the owner authorised deployment, accepting that the CA test import is pending. See DEPLOYMENT_LOG.md._

| | |
|---|---|
| Release | CA / Tally sales export (21-column profile `ca-sales-v2;cols=21;inv=first_row`) + invoice issue snapshot + UTC invoice timestamp |
| Package prepared | 2026-10-04 (local clock) |
| Technical verification | Complete (see README §7) |
| CA test import | **Pending.** `ca/CA_IMPORT_CHECKLIST.md` has not been run by the CA. Tally compatibility is **not** claimed |
| Deployment | **Deployed 2026-10-04**, migrations 11:40:32–33Z, backend 11:41:11–11:42:05Z, `index.html` 11:52:52Z. See DEPLOYMENT_LOG.md |
| Production baseline | Live files captured 2026-10-04: `routes.php` `f891d32c…` (= P21 release), `index.html` `58a040ed…` |

Still pending after deployment:
1. **The CA's test import** of `ca/SYNTHETIC_SAMPLE_CA_Sales_Export_21col.xlsx` (checklist in `ca/`). Tally compatibility is not claimed.
2. **The first real dispatch after 11:41:59Z.** It should create exactly one `invoice_issue_snapshots` row, and its PDF should match the snapshot and its export row (DEPLOYMENT_LOG.md, Pending).

Rollback, if ever needed, is in README §5. Never drop the snapshot or export-batch tables.
