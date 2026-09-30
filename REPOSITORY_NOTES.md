# SADMS repository — notes for the next developer

Prepared 2026-09-29 by Turning Point Infotech Pvt. Ltd. at handover. This repository is the source of the application
running at https://sadms.shop. **Baseline = production after the P18 deployment (2026-09-29 13:20Z):** all 83 backend
PHP files (`apps/api-php/src`, `bin`, `public_html/index.php`) are byte-identical to production (checked 2026-09-29);
`apps/web` = the source of the live frontend (`index.html` `b84fd560…`) **plus one undeployed change**: the sign-in
placeholder in `apps/web/src/pages/LoginPage.tsx` now reads "Enter your email or mobile number" (2026-09-30; no behaviour
change; tests, type check and build pass). The frontend source is therefore **not identical to production** until that
change is deployed.

Start with `HANDOVER/README_HANDOVER.md` and `HANDOVER/TECHNICAL_ARCHITECTURE_AND_MAINTENANCE.md`.

## What is here

| Path | Contents |
|---|---|
| `apps/web/` | React + TypeScript frontend (Vite). `package.json`; lockfile at the root (`package-lock.json`, npm workspaces) |
| `packages/shared/` | Shared types/labels consumed by `apps/web` |
| `apps/api-php/` | PHP 8.2 API (no framework): `src/`, `public_html/index.php`, `bin/` (scheduled jobs), `database/` (migrations, rollbacks, ledger), `scripts/` (backup, restore drill, test runner), `test_*.php`, `composer.json` + `composer.lock` |
| `apps/api-php/vendor/` | **Tracked on purpose.** mPDF 8.3.1 and its fonts (Devanagari PDFs) were vendored by hand under `vendor/mpdf_staging` with **no lockfile**, so they cannot be re-downloaded exactly; PhpSpreadsheet (Excel export) is locked in `composer.lock` but kept together with it because production runs this exact tree and has no Composer. Only mPDF's regenerable font cache (`…/tmp/`) is ignored |
| `apps/api/`, `docker-compose.yml` | Earlier Node/PostgreSQL implementation — **not deployed**, history only (its example/test database passwords are local-only defaults) |
| `HANDOVER/` | Client manual, technical guide, requirements status, access/backup/continuity, training/acceptance, evidence register, code findings, P18 release readiness, combined PDFs, verification evidence |
| `.release-audit/` | Release records: `release-packages/DEPLOYMENT_LOG.md`, per-release manifests/patches/checksums, rehearsal Dockerfile, the P15 off-site backup tooling, **P18 (deployed)** and **P19 (proposal only)** |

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
the next frontend deployment.

## Release status (2026-09-29)

* **P18** (OBS-1 driver data access, OBS-10 executive/retailer cancellation, OBS-2 manual Delivered after partial
  delivery): client-approved and **deployed 2026-09-29 13:20Z**.
  * Driver and Super Admin: tested production routes **passed** (owner-run check, 23/23).
  * Sales Executive S1–S5: isolated tests and code review **passed**; **production UI pending** (executive's device).
  * Retailer: production checks **not performed** — the only retailer account is suspended.
* **P19** (`.release-audit/release-packages/P19_PROPOSAL_admin_cancel_boundary/`): **proposal only — not approved,
  not deployed, not merged**; its files are not part of `apps/`.
