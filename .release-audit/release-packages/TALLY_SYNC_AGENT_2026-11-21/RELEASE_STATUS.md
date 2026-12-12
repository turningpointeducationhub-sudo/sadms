# PACKAGED 2026-12-12 — NOT DEPLOYED — deployment not authorised

| | |
|---|---|
| Release | Tally sync agent: SADMS posts invoices, credit notes, receipts and refunds into TallyPrime through an agent on the office PC (`docs/TALLY_SYNC.md`) |
| Source | Application code as merged in PR #1 (`a9672f0`, 2026-11-22). Office package: commit `de27c8b` |
| Package | Backend 13 files, 1 migration, frontend build (154 files, 127 to upload), office zip `SADMS-Tally-Agent-1.0.0-win-x64.zip` (`f7f48c74…`), 4 tools. `SHA256SUMS` covers the whole bundle |
| Technical verification | Complete on the production versions, PHP 8.2.33 and MariaDB 11.8.9 (README §7) |
| Production baseline | Expected: the CA / Tally export release's files (`routes.php` `9836e93c…`, `index.html` `67e03b42…`). Not re-checked on the server: `tools/preflight.sh` does that on the day |
| Deployment | **Not authorised. Nothing has been deployed** |

Before deployment:
1. **Owner authorisation.**
2. **Read-only preflight on the server** (`tools/preflight.sh`) on the day, after `sha256sum -c SHA256SUMS`.

Before sync is turned on (deploying sends nothing; sync stays off until an admin turns it on):
1. **The CA's scratch-company checklist** (`docs/TALLY_SYNC.md`), using the test files on the Tally Sync screen. It
   includes item 9: importing the same vouchers twice creates no duplicates. Tally compatibility is not claimed until
   it passes.
2. **Office PC:** 64-bit Windows 10 or 11. The launchers and the bundled `node.exe` have not been run on Windows yet.
   `check-setup.cmd` is the first check there.

Recommended: run the full backend regression on a machine with the pre-provisioned test databases. Here, every
existing suite gave the same result before and after the release.
