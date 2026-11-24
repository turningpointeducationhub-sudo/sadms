# SUPERSEDED (2026-11-24) — do not use; use `TALLY_SYNC_AGENT_2026-11-24`

This package was built on production as of 2026-10-04 (baseline `a7c1a7b`). Production has since received P22–P44. On
2026-11-23 its baseline check (README §3 step 3) found `routes.php`, `CaSalesExportService.php` and `index.html` changed and
stopped before any backup or change: **nothing from this package was deployed**. Its archive was uploaded to
`~/release_staging/TALLY_SYNC_AGENT_2026-11-21/` on the server and is not used. The same release, merged onto production
after P44, is `../TALLY_SYNC_AGENT_2026-11-24/`. This folder is kept as the record; its `build_package.sh` no longer
reproduces from the current branch.

---

_Original status:_

# PREPARED — technical verification complete (local) — deployment NOT authorised

| | |
|---|---|
| Release | Tally sync agent: SADMS posts sales invoices, credit notes, receipts and refunds (and the ledgers, units and stock items they need) into TallyPrime through a small agent on the office Tally PC. New **Tally Sync** screen (Super Admin). The CA / Tally export warns about invoices the agent already sent |
| Package prepared | 2026-11-22, on branch `claude/sleepy-bardeen-h9r6vx` = `main` (`a9672f0`, Tally sync merged) + the commits adding this folder, the deploy check script, one fix found while packaging (moving the start date later now also skips waiting items dated before it, so items queued during the CA's test and dated before the go-live start date are not sent) and documentation corrections. `main` does not have those yet |
| Technical verification | Complete locally (README §7) |
| Real TallyPrime | **Not tested.** Only a strict simulator. The CA's scratch-company test (README §3 step 10, checklist in `docs/TALLY_SYNC.md`) is the first real test. Tally compatibility is **not** claimed |
| Deployment | **Not authorised. Nothing has been deployed.** Deploying sends nothing to Tally: sync stays off until an admin turns it on |
| Expected production state | The CA / Tally export release of 2026-10-04 and nothing after it: `routes.php` `9836e93c…`, `CaSalesExportService.php` `31ab20fc…`, `CaSalesExportController.php` `25b6108b…`, `index.html` `67e03b42…`, migrations up to `2026_10_05_invoice_issue_snapshots.sql`. Taken from that release's record — **not checked on the server**; README §3 steps 2–3 check it there |

Before deployment:
1. **Owner authorisation.**
2. **Sign-in placeholder** (README §1 and §6): the build ships the repository's "Enter your email or mobile number", replacing the
   live placeholder that shows a deleted record's phone number. Default: ship it. To keep the live text instead, the package
   must be rebuilt with the deployed `LoginPage.tsx`.
3. **The other backend suites** on the PHP 8.2 + MariaDB 11.8 rehearsal stack. They need its pre-provisioned throwaway
   databases, which this environment does not have (they fail identically on the unchanged code here).

After deployment, in order:
1. The CA's scratch-company test with sync **off** (README §3 step 10). Never turn sync on while the company name points at the
   scratch company.
2. Install the agent on the Tally PC (`check-setup.cmd` must pass), set the real company name, turn sync on (README §3 step 11).

Rollback is in README §5. Never drop or empty `tally_sync_jobs`: it is the record of what is in Tally.
