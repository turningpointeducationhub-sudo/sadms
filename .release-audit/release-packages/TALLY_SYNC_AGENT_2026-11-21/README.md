# Tally sync agent — release record

**Status: local build, technically verified here — NOT packaged, NOT deployed, NOT run against a real TallyPrime.**

| | |
|---|---|
| What | Automatic posting of SADMS invoices, credit notes, receipts and refunds (and later cancellations) into the CA's TallyPrime company, through an agent on the office PC (`tools/tally-agent`). Design, accounting mapping, go-live checklist, deploy order and rollback: `docs/TALLY_SYNC.md` |
| Schema | `apps/api-php/database/migrations/2026_11_21_tally_sync.sql` — 3 new tables, additive, re-runnable. Rollback guidance (non-destructive): `2026_11_21_tally_sync.ROLLBACK.sql` |
| Backend | New: `src/Domain/Tally{Blocked,Documents,Entries,Xml,SyncSettings,SyncPlanner,SyncQueue,AgentTokens}.php`, `src/Http/Controllers/Tally{Agent,Sync}Controller.php`. Changed: `src/routes.php` (+14 routes, 2 `use` lines); `src/Domain/CaSalesExportService.php` + `src/Http/Controllers/CaSalesExportController.php` (the CA export warns about invoices the agent posted or queued, with a separate acknowledgement; no column or profile change) |
| Frontend | New `src/pages/TallySyncPage.tsx`; `App.tsx` (+1 lazy route `/tally-sync`, Super Admin), `components/layout/AppShell.tsx` (+1 nav entry), `pages/CaTallyExportPage.tsx` (agent warning + acknowledgement, history note) |
| Agent | `tools/tally-agent/` — Node.js 18+, no dependencies. Installed on the office Tally PC per its README |
| Existing behaviour | Unchanged. No existing write path touched; sync is off until an admin configures and enables it |

## Verification (2026-11-22, local PHP 8.3 + MariaDB 10.11, Node 22)

| Suite | Result |
|---|---|
| `apps/api-php/test_tally_sync.php` (strict simulated TallyPrime) | 44 / 44 |
| Negative control: round-off line removed from the voucher builder | 9 checks fail as expected (unbalanced invoice blocked); restored, no diff |
| `apps/api-php/test_tally_sync_agent_e2e.php` (real `public_html/index.php` + real agent + simulator over HTTP) | 6 / 6 |
| `tools/tally-agent` `npm test` | 11 / 11 |
| `apps/web` vitest (full) / `tsc --noEmit` / production build | 84 files, 924 tests / clean / OK |
| `apps/api-php/test_ca_sales_export.php` | 46 / 46 — the original 42 unchanged (with and without the agent tables) + 4 for the agent warning; negative control (guard removed) fails 2 |
| Route table: old vs new, compared by reflection | 208 existing routes identical (order, roles, capabilities); 14 added, all under `/tally-agent` and `/tally-sync` |
| Other backend suites | Need the pre-provisioned throwaway databases, which this environment does not have (they fail identically on the original `routes.php`) — run them on the rehearsal stack before release |

## Before deployment

1. Owner authorisation.
2. Backend suite on PHP 8.2 + MariaDB 11.8 (rehearsal image), as for every release.
3. **CA scratch-company test** — the checklist in `docs/TALLY_SYNC.md` (*Before going live*), including item 9
   (importing the same vouchers twice creates no duplicates). Tally compatibility is not claimed until it passes.
4. Package with checksums and the live-baseline check of `routes.php`, `CaSalesExportService.php`,
   `CaSalesExportController.php`, `App.tsx`, `AppShell.tsx` and `CaTallyExportPage.tsx`, as in earlier packages; deploy
   in the order in `docs/TALLY_SYNC.md`.
