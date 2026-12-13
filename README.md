# SADMS — Sales & Distribution Management System

Sales-force automation and order management for a wholesale distributor: field sales orders, invoicing, delivery planning with proof of delivery, partial delivery and returns, credit notes, payments, incentives, attendance and reporting.

**Runs in production at https://sadms.shop** — React SPA + PHP 8.2 API on MariaDB 11.8, on Hostinger shared hosting. (The earlier Node/Postgres design is archived in `docs/legacy-node/`; it is not what runs.)

| Read | For |
|---|---|
| [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) | how it is built and the delivery/credit-note model |
| [docs/OPERATIONS.md](docs/OPERATIONS.md) | routine checks, backups, restore, migrations, testing discipline |
| [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) | the deploy and rollback procedures |
| [docs/API-ROUTES.md](docs/API-ROUTES.md) | every route and its roles (generated) |
| [docs/TALLY_SYNC.md](docs/TALLY_SYNC.md) | the Tally sync agent: automatic posting of invoices, credit notes, receipts and refunds into TallyPrime (local build, not deployed); office setup in [tools/tally-agent/README.md](tools/tally-agent/README.md) |
| [apps/api-php/database/MIGRATIONS.md](apps/api-php/database/MIGRATIONS.md) | verified applied state of every migration |
| [.release-audit/](.release-audit/) | per-phase release records and the pending release packages |

## Layout
`apps/web` (SPA) · `apps/api-php` (API: `src/`, `database/migrations`, `database/rollbacks`, `scripts/`, `test_*.php`) · `packages/shared` · `tools/tally-agent` (Windows agent for TallyPrime, Node.js) · `apps/api` (legacy Node, not deployed).

`apps/sales-agent` is separate from the production app: the AI sales assistant (website chat + WhatsApp) and landing page used to sell SADMS to other distributors. See [apps/sales-agent/README.md](apps/sales-agent/README.md).

## Tests
```bash
cd apps/web && npx vitest run && npx tsc --noEmit          # frontend
cd apps/api-php && scripts/run_backend_tests.sh             # backend — sequential only, needs a local MySQL/MariaDB with the throwaway test databases
cd tools/tally-agent && npm test                            # Tally agent (Node.js 18+, no dependencies)
```
Before a release also run the backend suite on PHP 8.2 + MariaDB 11.8 (see `docs/OPERATIONS.md`).

## Status
Delivery planning, proof of delivery, partial delivery recording and credit notes are live. Remaining work (company settings, closure, returns, re-planning, operations) is packaged, tested locally and **not yet deployed** — see `.release-audit/release-packages/README.md`.
