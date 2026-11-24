# PREPARED — technical verification complete (local) — not yet deployed

| | |
|---|---|
| Release | Tally sync agent: SADMS posts sales invoices, credit notes, receipts and refunds (and the ledgers, units and stock items they need) into TallyPrime through a small agent on the office Tally PC. New **Tally Sync** screen (Super Admin). The CA / Tally export warns about invoices the agent already sent |
| Package prepared | 2026-11-24, on branch `claude/sleepy-bardeen-h9r6vx`: production after P44 (branch `production-mirror-2026-11-23`, `51256d7`) merged with the Tally release. Replaces `TALLY_SYNC_AGENT_2026-11-21` |
| Technical verification | Complete locally, on production's code plus this release (README §7) |
| Real TallyPrime | **Not tested.** Only a strict simulator. The CA's scratch-company test (README §3 step 10, checklist in `docs/TALLY_SYNC.md`) is the first real test. Tally compatibility is **not** claimed |
| Deployment | **Not deployed.** The owner asked for deployment (2026-11-23). Deploying sends nothing to Tally: sync stays off until an admin turns it on |
| Expected production state | Production after P44, as recorded read-only on 2026-11-23 (`PRODUCTION_STATE_2026-11-23/`): `routes.php` `c70599a1…`, `CaSalesExportService.php` `78fd3129…`, `CaSalesExportController.php` `25b6108b…`, `index.html` `52346af6…`, 34 migrations in `schema_migrations`. README §3 steps 2–3 check it again on the server; any later deployment means this package must be rebuilt |

Before deployment:
1. **Sign-in hint** (README §1): the build ships the repository's "Enter your email or mobile number" (English, Hindi,
   Marathi), replacing the live text that shows a deleted record's phone number. Accepted by the owner on 2026-11-23.
2. **Recommended:** the 88 database test suites on the PHP 8.2 + MariaDB 11.8 rehearsal stack. They need its
   pre-provisioned throwaway databases, which this environment does not have; their results here are the same with and
   without this release.

After deployment, in order:
1. The CA's scratch-company test with sync **off** (README §3 step 10). Never turn sync on while the company name points at the
   scratch company.
2. Install the agent on the Tally PC (`check-setup.cmd` must pass), set the real company name and start date, turn sync on
   (README §3 step 11).

Rollback is in README §5. Never drop or empty `tally_sync_jobs`: it is the record of what is in Tally.
