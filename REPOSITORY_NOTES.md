# SADMS repository — notes for the next developer

Prepared 2026-09-29 by Turning Point Infotech Pvt. Ltd. at handover; updated 2026-10-05. This repository is the source
of the application running at https://sadms.shop.

**Current baseline (2026-10-05) = production after the CA / Tally Export release (2026-10-04 11:52Z)**, which includes
P18, P20, P21 (+P21a, P21b) and the CA / Tally Export with the invoice issue snapshot:

* **Backend:** every live application file on the server (`src/`, `bin/`, `scripts/`, `public_html/index.php`, 95 files)
  is byte-identical to `apps/api-php` here (checked read-only on 2026-10-05). Migrations applied in production up to
  `2026_10_05_invoice_issue_snapshots.sql` are in `apps/api-php/database/migrations/`.
* **Frontend:** building `apps/web` with `VITE_API_URL=https://sadms.shop/api/v1` reproduces the live `index.html`
  (`67e03b42…`) and all 81 deployed files byte-for-byte, **except for one undeployed change**: the sign-in placeholder in
  `apps/web/src/pages/LoginPage.tsx` reads "Enter your email or mobile number". The deployed LoginPage placeholder showed
  a phone number matching a deleted production record, so it is intentionally not stored here.

Start with `HANDOVER/README_HANDOVER.md` and `HANDOVER/TECHNICAL_ARCHITECTURE_AND_MAINTENANCE.md`.

## What is here

| Path | Contents |
|---|---|
| `apps/web/` | React + TypeScript frontend (Vite). `package.json`; lockfile at the root (`package-lock.json`, npm workspaces) |
| `packages/shared/` | Shared types/labels consumed by `apps/web` |
| `apps/api-php/` | PHP 8.2 API (no framework): `src/`, `public_html/index.php`, `bin/` (scheduled jobs), `database/` (migrations, rollbacks, ledger), `scripts/` (backup, restore drill, test runner), `test_*.php`, `composer.json` + `composer.lock` |
| `apps/api-php/vendor/` | **Tracked on purpose.** mPDF 8.3.1 and its fonts (Devanagari PDFs) were vendored by hand under `vendor/mpdf_staging` with **no lockfile**, so they cannot be re-downloaded exactly; PhpSpreadsheet (Excel export) is locked in `composer.lock` but kept together with it because production runs this exact tree and has no Composer. Only mPDF's regenerable font cache (`…/tmp/`) is ignored |
| `apps/api/`, `docker-compose.yml` | Earlier Node/PostgreSQL implementation — **not deployed**, history only (its example/test database passwords are local-only defaults) |
| `HANDOVER/` | Client manual, technical guide, requirements status, access/backup/continuity, training/acceptance, evidence register, code findings, P18 release readiness, combined PDFs, verification evidence, `SADMS_Client_Visual_Guide_Hindi/` (Hindi client guide PDF + editable HTML/Mermaid sources; its two scenario-harness scripts are kept outside the repository because they contain synthetic test credentials) |
| `.release-audit/` | Release records: `release-packages/DEPLOYMENT_LOG.md`, per-release manifests/patches/checksums, rehearsal Dockerfile, the P15 off-site backup tooling, **P18, P20/P21 (`P20_toast_notifications`, `P21_RELEASE_2026-10-02`) and the CA / Tally Export (`CA_TALLY_EXPORT_RELEASE_2026-10-05`) — deployed**, and **P19 (proposal only)**. Newer packages keep manifests, deployment logs, checksums and patches only; built bundles, screenshots and production evidence stay outside |

## Setup (summary; details in the technical guide §20)

```bash
npm ci                                             # root: installs workspaces
cd apps/web && npx vitest run && npx tsc --noEmit  # frontend tests
VITE_API_URL=https://sadms.shop/api/v1 npm run build
cd apps/api-php && scripts/run_backend_tests.sh    # backend suites; local MySQL/MariaDB; run SEQUENTIALLY
```
Server configuration: copy `apps/api-php/.env.example` (variable names only) to `.env` outside the web root and fill it
through the secure credential process. Production stack: PHP 8.2.33, MariaDB 11.8.9 (rehearsal image:
`.release-audit/release-packages/rehearsal/Dockerfile`). The base database schema (before 2026-09-04) has no migration
file; create environments from a sanitised backup.

## Not in this repository (by design)

`.env` files and all credentials; database contents and dumps; uploaded images, selfies and delivery proofs; server
logs; `node_modules/`; built `dist/`; restricted reconciliation reports; two internal documents naming retailers and
balances. Test and legacy files that contained real personal data (a staff name/e-mail; an active executive's and the
Super Admin's phone numbers, incl. +91 variants) use synthetic values here (tests pass). The former login-screen
placeholder number (it matched a deleted production record) is replaced in source; the live site still shows it until
the next frontend deployment. Production server copies of old database dumps and `*.bak` files are not source and are
not included.

## Release status (2026-10-05)

* **P18** (OBS-1 driver data access, OBS-10 executive/retailer cancellation, OBS-2 manual Delivered after partial
  delivery): client-approved and **deployed 2026-09-29 13:20Z**.
  * Driver and Super Admin: tested production routes **passed** (owner-run check, 23/23).
  * Sales Executive S1–S5: isolated tests and code review **passed**; **production UI pending** (executive's device).
  * Retailer: production checks **not performed** — the only retailer account is suspended.
* **P19** (`.release-audit/release-packages/P19_PROPOSAL_admin_cancel_boundary/`): **proposal only — not approved,
  not deployed, not merged**; its files are not part of `apps/`.
* **P20 + P21 + P21a + P21b** (toast placement; driver Delivered screen with Full / Partial / Cancel Delivery and payment at
  the door; UPI QR; pending-cheque reservation): **deployed 2026-10-02** (migration `2026_10_02_driver_delivery_collections`).
  Business UPI details are not yet set in production.
* **CA / Tally Export + invoice issue snapshot + UTC invoice date:** **deployed 2026-10-04** (migrations
  `2026_10_04_ca_sales_export_batches`, `2026_10_05_invoice_issue_snapshots`). The CA's Tally test import and the first real
  dispatch snapshot/PDF check are still pending.
* **Tally sync agent (local build 2026-11-21, packaged 2026-12-12): not deployed (deployment not authorised), not yet
  run against a real TallyPrime.** Posts invoices, credit notes, receipts and refunds into the CA's TallyPrime company
  through an agent on the office PC (`tools/tally-agent`), replacing manual entry. Additive migration `2026_11_21_tally_sync.sql`, new `Tally*` backend
  classes, 14 new routes, the `/tally-sync` screen; the CA export now warns about invoices the agent posted or queued
  (separate acknowledgement, no column change). No existing write path changed. Design, go-live checklist and deploy
  order: `docs/TALLY_SYNC.md`. Release package (files, checksums, tools, procedure, and the office PC's zip with its
  own Node.js): `.release-audit/release-packages/TALLY_SYNC_AGENT_2026-11-21/`.
* Known workflow limitations documented in `HANDOVER/SADMS_Client_Visual_Guide_Hindi/evidence/EVIDENCE_AND_LIMITATIONS.md`
  are **not** fixed in this source.
