# P28D1 — guarded P28d rollback tool (refuses while P29 or any later release is installed)

**Status: PACKAGED LOCALLY, NOT INSTALLED, NOT APPROVED.** Prepared 2026-10-23 at the owner's request. Production unchanged.
coupgrade.com and the CRM are out of scope.

## Why
P28d's `tools/9_rollback.sh` (sha256 4a49b89b…) refuses only when P28d records exist. Production has **no** P28d record yet and
P29 is now installed on top of P28d. Run in that state, the original tool switches the loading gate OFF, puts the P28c
index.html and the six P28c files (including a P28c routes.php) over P29, removes the P28d files — and only then stops with
"src/ is not the P28c state", leaving P29's files behind. Rehearsed (section G of `evidence/rehearsal_P28d1.log`): gate OFF,
index 107f28e4, P29 file left, exit 5.

## What changes
Only the staged tool `~/release_staging/P28D_LOADING_CONFIRMATION_2026-10-22/tools/9_rollback.sh` on the server.
No application file, no database, no public_html file, no setting. `tools_to_install/9_rollback.sh` sha256 in
`tools_to_install/9_rollback.sh.sha256`; exact diff `original/9_rollback.sh.P28D1.diff` (2 lines replaced, 36 added; nothing
after the guard changed). The new **guard runs after the existing checks and before any change**, read-only:

| Guard | Refuses (exit 7, nothing changed) when |
|---|---|
| later release backup | a `pre_*` backup newer than the given P28d backup exists in `~/sadms_release_backups` — unless `--later-releases-rolled-back` is given (it skips nothing else) |
| src/ (every file, PHP and non-PHP) | any live file is neither the P28c version (from the backup's `src.tar.gz`) nor the P28d package version, or any P28c file is missing |
| frontend | live index.html is neither P28d a8335be9 nor P28c 107f28e4 / P28c1 1fa2c789 |
| entry point | public_html/index.php differs from the backup's hash list |
| database | ledger ≠ backup + 1, or M14 missing (a later migration exists) |

Kept unchanged: the refusal while any P28d record exists (exit 4, no override), the backup checksum and backup-index checks,
and the whole rollback after the guard. New `--check`: runs every check and stops before any change. A partial P28d install
(any mix of P28c/P28d files) is still accepted, as before.

## Rehearsal (`evidence/rehearsal_P28d1.log`; PHP 8.2 container, fictional clone of the P28c state; P28d, P28D1 and P29 each
installed with their own package tools)
* Install tool: dry run (changes nothing), apply, apply again (ALREADY INSTALLED), restore (original 4a49b89b back, bytes
  unchanged), apply; application, schema and data unchanged by it.
* A — P28d only, no records: `--check` allowed, nothing changed.
* **B1 — P29 installed: `--check`, the real run, and the real run with `--later-releases-rolled-back` all REFUSED (exit 7);
  src, public_html, schema and data fingerprints identical before/after each; gate still live; P29 and P28d routes 401.**
* C — after P29's own rollback: refused without the flag (newer P29 backup); with the flag `--check` allowed.
* D — refused (exit 7, unchanged) for: another frontend only, a later migration, a changed non-PHP src file, a changed
  index.php, an extra src file.
* E — existing restriction: with a P28d record (bypass window opened with tools/7) REFUSED (exit 4), unchanged.
* **F — permitted state (P28d only, no records): the guarded rollback ran: gate off, index → P28c 107f28e4, src = P28c (100
  PHP files), P28d route 404; then 9b: schema IDENTICAL to the backup's pre-M14 schema.**
* G — the original tool in the P28d + P29 state (evidence of the gap): changed files and the gate, then failed (exit 5).

## Proposed installation (needs the owner's approval; one short read-mostly session on the server)
Coordinate with the P29 session first (exclusive production access), then:
1. Upload this folder to `~/release_staging/` (umask 077) and run `sha256sum -c SHA256SUMS` there.
2. `bash tools/1_install_guarded_rollback.sh ~/sadms_release_backups/pre_p28d_20261022_191836Z` — dry run: must print
   "WOULD INSTALL … over the original (4a49b89b…)". Stop on anything else.
3. `… --apply` — renames the original in place to `9_rollback.sh.superseded_by_P28D1` (bytes unchanged), copies it with its
   hash into `~/release_staging/_P28D1_superseded_tools/`, installs the guarded tool with the original's mode, writes
   `TOOLS_CHANGED_BY_P28D1.txt`, then runs the guarded tool with `--check`. **Expected answer today: REFUSED, exit 7** (the
   P29 backups `pre_p29_20261022_201917Z` / `pre_p29_20261022_204929Z` are newer, and P29's files are live).
4. Record the output in the P28d DEPLOYMENT_LOG. Undo: `… --restore` (puts the original back).
Effect on other tools: the staged P28d `SHA256SUMS` will no longer verify for `tools/9_rollback.sh` (P28d's preflight, no
longer needed, would report it); the note file says so. P28d's 9b, 7 and 6 are unchanged.

## A. Approval wording (owner)
> **I approve installing P28D1_ROLLBACK_GUARD_2026-10-23 on the sadms.shop server: replace only the staged tool
> ~/release_staging/P28D_LOADING_CONFIRMATION_2026-10-22/tools/9_rollback.sh (sha256 4a49b89bf0e14dbe83c2a2726002da3618fc7458903910ca2376b6ff375a2e3b)
> with the guarded version (sha256 ad1a30e65446bba95215542b2905e0485b65538b006a7fffe3788a43ee06bce0) using tools/1_install_guarded_rollback.sh (sha256 447b070e8ed6dd89ef21ea2fb53d5cdf03b59192e64a644153d3206880c0acb7): dry run first,
> then --apply, keeping the original unchanged as 9_rollback.sh.superseded_by_P28D1 and in ~/release_staging/_P28D1_superseded_tools/.
> No application file, database, public_html file or setting is changed, and no rollback is run; the guarded tool's --check is
> expected to answer REFUSED while P29 is installed. Coordinate exclusive production access with the P29 session first. Stop on
> any unexpected output. Do not change coupgrade.com or the CRM.**
