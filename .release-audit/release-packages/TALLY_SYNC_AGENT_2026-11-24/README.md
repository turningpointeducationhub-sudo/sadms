# Tally sync agent release — deployment package (P44 baseline)

**Technical verification complete (local) — the owner asked for deployment (2026-11-23) — CA scratch-company test happens after deploy, with sync OFF.**

This package replaces `TALLY_SYNC_AGENT_2026-11-21`, which was built on the 2026-10-04 production. Production has since
received P22–P44, so that package's baseline check refused it on 2026-11-23 and nothing was deployed. This one is built on
production as it was checked read-only on 2026-11-23 (`PRODUCTION_STATE_2026-11-23/`).

Paths below are relative to this folder; the server app root is `~/domains/sadms.shop`. Verify integrity first:
`sha256sum -c SHA256SUMS`. Design and operations: `docs/TALLY_SYNC.md` in the repository.

Built from the repository by `build_package.sh` (reproducible: the same commit gives byte-identical files). The repository
keeps this README, the status, the scripts, checks, hash lists and diffs; the built files (`backend/files/`,
`migrations/`, `frontend/dist/`, `agent/sadms-tally-agent/`) travel in `TALLY_SYNC_AGENT_2026-11-24.tar.gz`.

## 1. What ships

### Migration (apply FIRST)
| File | sha256 | Creates |
|---|---|---|
| `migrations/1_2026_11_21_tally_sync.sql` | `11686aa028d7096297d8f6a4dd30576ea1955715e834892eca2fe1bd86321d81` | `tally_sync_jobs`, `tally_sync_job_deps`, `tally_agent_tokens` |

Additive, re-runnable (`CREATE TABLE IF NOT EXISTS` only). `1_2026_11_21_tally_sync.ROLLBACK.sql` is non-destructive guidance
and drops nothing. Unchanged from the earlier package. Checked against a database rebuilt from production's structure plus
all 17 later migrations (§7).

### Backend: 14 files (app-root-relative paths in `backend/files/`; all hashes in `backend/DEPLOY_FILES.sha256`)
| File | Kind | sha256 |
|---|---|---|
| `src/Domain/TallyBlocked.php` | new | `4dc2ea1e25a2e7bc3dbce3239ce6400a1a130fb8b85756f967e8f81a2849f7f7` |
| `src/Domain/TallyDocuments.php` | new | `2d72d5fd34b2ba47da7714b40f7a0722ff1ebaf2ee8e422e545aa0163d986796` |
| `src/Domain/TallyEntries.php` | new | `8737ce04d441406f8da431fc2e27dadf26afc78e4a5624a4dace8e79ef880aee` |
| `src/Domain/TallyXml.php` | new | `5ccc2caf47c9c4f5c67c3eb9de37d37a327071311321961070d6c25fe33cbda4` |
| `src/Domain/TallySyncSettings.php` | new | `16103a480bf71ff87764071df6a758899b81f6c6279f2b328cf3b5d0872b4d7e` |
| `src/Domain/TallySyncPlanner.php` | new | `e9347d6aeec0744cd2b4e622149943c5dcc922cdf0fbf5fb71664f8c10ddd497` |
| `src/Domain/TallySyncQueue.php` | new | `d73af3d409b391eddbe4c14720483ae5516e8ce928570fac1ad3026e7d0dac15` |
| `src/Domain/TallyAgentTokens.php` | new | `7e56992fe2a242cb1e7c711dd3319f73a15b227272550bfa206156d9297f9b75` |
| `src/Http/Controllers/TallyAgentController.php` | new | `4b373c31391125e00c76b5a12a64b474ea86d3f52953580a638d829a2f4dc22d` |
| `src/Http/Controllers/TallySyncController.php` | new | `1b870060ab719eb1154eb3bed923b1d72b88aef458f5f22e7741df71a352b6f9` |
| `scripts/tally_sync_deploy_check.php` | new (read-only tool, outside `public_html`) | `fafe8980597f6adb56b9e5ac106d3cdd425d00d3f9ea1f1af94448c698f572d4` |
| `src/Domain/CaSalesExportService.php` | changed (+57 −5) | `9d1c6bf7cb377102797a44e1a039a65b604595083efbab534920f2e3d8a666e1` |
| `src/Http/Controllers/CaSalesExportController.php` | changed (+1) | `946037291043da7378a695bdefa494d615d3ccd9b839a027bd34baa6478e1cc0` |
| `src/routes.php` | changed (+25: 2 `use` lines, 14 routes, comments) | `3ceb80282302a4a7a36f38a16af84181553226ed8eabb627437c34b22cb76041` |

The 10 Tally classes are byte-identical to the earlier package. **Expected production baseline of the 3 changed files** —
`backend/EXPECTED_PRODUCTION_BASELINE.sha256`: `routes.php` `c70599a1…`, `CaSalesExportService.php` `78fd3129…`,
`CaSalesExportController.php` `25b6108b…`. These are the live files recorded read-only on 2026-11-23
(`PRODUCTION_STATE_2026-11-23/backend_files.sha256`) and the production-mirror commit `51256d7`; `build_package.sh` refuses
to build if they differ. The diffs in `backend/patches/` contain only this release's changes, so copying the whole files is
safe **for that baseline only**. The 11 new files must be **absent** on the server.

### Frontend: full build in `frontend/dist/` (166 files; all hashes in `frontend/DIST_FILES.sha256`)
- **`index.html` `c953ea5fee3b0025b4bf53d62fcaada7d5d914e0875ab475ec5702b5350b0f42`** — replaces live **`52346af6…`** (P44).
- **Upload: 142 new assets** (`frontend/UPLOAD_LIST_new_assets.txt`), then `index.html` last. **23 asset names are already on
  the server** (`frontend/EXPECTED_ON_SERVER_not_uploaded.txt`), read from the live list of all 5,855 files in
  `public_html/assets` (`PRODUCTION_STATE_2026-11-23/public_html_assets.sha256`): 18 JS/CSS/font files byte-identical to this
  build, and 5 source maps (`frontend/EXPECTED_ON_SERVER_bytes_differ.txt`) with the same names but other bytes — maps embed
  build paths and are read only by browser developer tools. Nothing on the server is overwritten. `tools/install_frontend.sh`
  does the copy, the checks and the switch (§3 step 8). All three lists are derived by `build_package.sh`.
- Built with `VITE_API_URL=https://sadms.shop/api/v1`; no development API address in any JS/HTML (checked by the build).
- **Includes the sign-in hint change** already in the repository: `login.identifierPlaceholder` in
  `apps/web/src/i18n/messages.{en,hi,mr}.ts` reads "Enter your email or mobile number" (and its Hindi / Marathi
  equivalents), replacing the live text, which shows a phone number matching a deleted record (`REPOSITORY_NOTES.md`). The
  owner accepted this on 2026-11-23. To keep the live text instead, the package must be rebuilt with the deployed strings
  (kept outside the repository) — every frontend hash changes then.
- Source changes against the baseline: `frontend/release_source_vs_baseline_source.diff` (App.tsx, AppShell.tsx,
  CaTallyExportPage.tsx, new TallySyncPage.tsx).

### Agent: `agent/sadms-tally-agent/` (also `SADMS-Tally-Agent-1.0.0.zip`)
For the office PC where TallyPrime runs; installed per its `README.md` (Node.js LTS, `config.json` with the token from the
Tally Sync screen, `check-setup.cmd`, `install-autostart.cmd`). Hashes in `agent/AGENT_FILES.sha256`; Windows scripts have
Windows line endings. No credentials inside — the token is created after deployment. **Unchanged since the earlier package**:
the zip is byte-identical (`490998bc219ea52180e3108328d6f2308a9843955205c2784612fc2bde1cf912`).

### Also included
- `tools/backup_before_release.sh`, `tools/apply_migration.sh` (+ `tools/dbconf.php`), `tools/install_backend.sh`,
  `tools/install_frontend.sh`: server helpers, each stopping on anything unexpected. Database credentials are read from the
  app's `.env` by the app's own `Config` class into a mode-600 temporary option file, deleted on exit; never printed.
  Unchanged from the earlier package; exercised end to end on the new baseline (§7).
- `checks/DEPLOY_CHECKS.sql`: manual SQL equivalents of the deploy check, the ledger insert (B3), and the go-live /
  rollback queries. The primary check is `scripts/tally_sync_deploy_check.php`.

## 2. Ordering rules
- **Migration before any new PHP.** The new classes read the three tables. (The changed CA export still works without
  them, but the Tally Sync screen and the agent routes would error.)
- **Backend before frontend.** The new screen calls the new routes; the old frontend never calls them.
- **Within the backend:** the 10 new classes first, then `CaSalesExportService.php`, then `CaSalesExportController.php`,
  then **`routes.php` last**. Staged copy plus atomic `mv`, at least 5 s apart (opcache revalidates every 2 s).
- **`index.html` last.** Upload new assets first; never overwrite existing ones; then rename `index.html` in atomically.
- **Agent and go-live last**, after the CA's scratch-company test (§3 step 10). **Deploying sends nothing to Tally**: sync is
  off until an admin turns it on.

## 3. Procedure
Copy the package to the server as `~/release_staging/TALLY_SYNC_AGENT_2026-11-24/` and `cd` there. The older folder
`~/release_staging/TALLY_SYNC_AGENT_2026-11-21/` (uploaded 2026-11-23, refused at step 3) is not used; leave it.

1. **Integrity:** `sha256sum -c SHA256SUMS` — all OK.
2. **Preflight (read-only):** `cd ~/domains/sadms.shop/src && php -- --phase=pre --env=../.env < ~/release_staging/TALLY_SYNC_AGENT_2026-11-24/backend/files/scripts/tally_sync_deploy_check.php` — **stop on any FAIL**.
3. **Baseline:** `cd ~/domains/sadms.shop && sha256sum -c ~/release_staging/TALLY_SYNC_AGENT_2026-11-24/backend/EXPECTED_PRODUCTION_BASELINE.sha256`
   must print 3 × OK; `sha256sum public_html/index.html` must be `52346af6d2b5cee00ffb7693c74331a653821d6fb611d002be31a35fb05a8461`;
   none of the 11 new backend files may exist. **If anything differs, stop**: production changed since packaging; rebuild.
4. **Backup:** `bash tools/backup_before_release.sh` → `~/sadms_release_backups/pre_tallysync_<UTC>/` (mode 700): database dump
   (`gzip -t` and completion checked), `src/` tarball, the 3 files to be replaced + `index.html`, a `public_html` manifest and
   `BACKUP_SHA256SUMS`. Record the printed path; keep a copy of the dump off the server.
5. **Migration:** `bash tools/apply_migration.sh migrations/1_2026_11_21_tally_sync.sql` (refuses any other file, or this one
   if its checksum differs).
6. **Schema check:** step 2 again with `--phase=post` — all tables, columns, keys, collations and foreign keys PASS; then record
   the ledger: `checks/DEPLOY_CHECKS.sql` section **B3**. (Stopping here is safe: the old code ignores the new tables.)
7. **Backend:** `bash tools/install_backend.sh` — refuses, changing nothing, unless the 3 files it replaces are the expected baseline
   and the 11 new ones are absent; installs each as a staged copy (sha256, `php -l` with the server's PHP) renamed into place, in
   the §2 order, `routes.php` last, 5 s apart; prints the UTC time of each file — **record them**. Safe to re-run after an
   interruption (files already in place are left as they are).
8. **Frontend**, three commands, each stopping on anything unexpected:
   - `bash tools/install_frontend.sh assets` — refuses if any of the 142 names already exists with other bytes or any of the 23
     is missing; copies the 142 with mode 644 (never `rsync -a`: it would copy the staging folder's permissions onto live
     directories); verifies them and the 18 identical ones by sha256. Nothing is overwritten or deleted.
   - `bash tools/install_frontend.sh verify-https` — every JS/CSS/font of this build served from `https://sadms.shop` with
     HTTP 200, the right type and the right bytes.
   - `bash tools/install_frontend.sh index` — only if every asset is in place and the live `index.html` is still `52346af6…`:
     staged copy, sha256 check, atomic `mv`. **Record the time (UTC).**
9. **Post-deployment checks:** §4.
10. **CA scratch-company test (sync stays OFF):** on the Tally Sync screen set the **scratch** company name, the start date and
    the ledger names; save; click *Check for new documents* (queues only); download the two test files; the CA imports them in a
    copy of the company and works through the checklist in `docs/TALLY_SYNC.md` — including importing the vouchers file a
    second time (no duplicates). **Never turn sync on while the company name points at the scratch company.**
11. **Go-live (after a pass):** set the **real** company name and the start date (the day after the last invoice the CA already has
    in Tally — items queued in the test that are dated before it are then skipped automatically); look at the work list; install the
    agent on the Tally PC (`agent/sadms-tally-agent/README.md`; `check-setup.cmd` must pass); turn sync on; watch the screen until
    the first items show *In Tally*.

## 4. Post-deployment checks (read-only; no test orders, invoices, payments, tokens or sync jobs in production)
- **Files:** deployed sha256 of the 14 backend files = `backend/DEPLOY_FILES.sha256`; `index.html` = `c953ea5f…`; `src/` differs from
  the backup tarball by exactly the 13 `src/` files; `public_html` differs from the backup manifest only by added assets + `index.html`.
- **Routes:** unauthenticated `POST /api/v1/tally-agent/poll` → **401** `AGENT_TOKEN_INVALID`; unauthenticated `GET /api/v1/tally-sync/status`
  → **401**; an existing non-admin account (never create one) → **403**; `GET /api/v1/ca-export/sales/profile` unauthenticated → 401 (unchanged).
- **Screens (Super Admin):** *Tally Sync* opens: Sync **Off**, agent "Not set up yet", nothing listed. *CA / Tally Export*: preview a recent
  range — same invoice count and totals as before the release, and no Tally-agent warning (nothing queued).
- **Deploy check** `--phase=post`: all PASS, ledger recorded, "sync is off".
- **Logs:** no new PHP errors in `~/domains/sadms.shop/error_log`.

## 5. Rollback (data-preserving)
**Never drop or empty `tally_sync_jobs`**: its synced rows are the record of what is in Tally, with the exact XML sent and
TallyPrime's answer; without it a re-release would post everything again.

| Problem | Action | Effect |
|---|---|---|
| Anything goes wrong after go-live | Tally Sync screen: turn sync **off**, or **revoke** the agent token | Immediate, no deploy. Nothing more is sent |
| Frontend only | Restore `index.html` from the backup (`52346af6…`); its assets are still on the server | Tally Sync screen and the CA export's agent warning disappear; nothing else changes |
| Backend API | Restore the 3 backed-up files (`routes.php` first, then the CA export pair), then remove the 11 new files | `/tally-*` routes return 404; CA export as in P44; tables and their rows stay |
| Schema | None needed — old code ignores the tables | — |

Vouchers already posted stay in Tally (a code rollback cannot undo that). Before any rollback after go-live, run
`checks/DEPLOY_CHECKS.sql` section **D** and keep its list with the release record.

## 6. Frontend build proof
1. **Baseline = production.** Branch `production-mirror-2026-11-23` (`51256d7`) was checked read-only against the server on
   2026-11-23: all 117 live backend files byte-identical, and a build with the deployed sign-in strings (kept outside the
   repository) reproduces live `index.html` `52346af6…` and all 86 deployed JS/CSS/font files.
2. **Consistent here.** Building `51256d7` in this environment with the repository's sign-in strings gives the same 86 JS/CSS/font
   files: 19 are byte-identical to live files, and 67 are renamed because the strings sit in the bundle the entry chunk imports,
   which renames every chunk that embeds the entry's hashed name. So most chunk names are new whichever strings ship. What is on
   the server is read from the live list, not inferred: 23 of this build's asset names are there — 18 byte-identical, 5 source maps
   with other bytes — and the other 142 are new.
3. **Release** = `51256d7` + the 4 source files in `frontend/release_source_vs_baseline_source.diff`, built twice with identical output
   (`build_package.sh` refuses any drift from `DIST_FILES.sha256`).
4. Release tree: `tsc --noEmit` clean; vitest **106 files / 1171 tests** passed (production's 103 / 1150 + the 21 Tally tests).

## 7. Verification summary (local: PHP 8.3, MariaDB 10.11, Node 22; on the merged tree = production + this release)
| Check | Result |
|---|---|
| `test_tally_sync.php` (strict simulated TallyPrime) | 46 / 46; negative control: round-off line removed fails 9 |
| `test_tally_sync_agent_e2e.php` (real `public_html/index.php` with production's full route table + real agent + simulator over HTTP) | 6 / 6 |
| `test_ca_sales_export.php` | 65 / 66: the 4 agent-warning checks pass (negative control: guard removed fails 2). The one failure ("rate mismatch", warning `RATE_DIFFERS_FROM_CURRENT_PRODUCT`) fails identically on the unmodified production mirror — no live file contains that code; not related to this release |
| Production's whole backend suite, with and without this release | Every one of its 94 test files gives the same result on both trees (6 pass; 88 need the throwaway databases of the PHP 8.2 + MariaDB 11.8 rehearsal stack); plus the 2 Tally suites pass |
| Route table, live vs release (reflection) | All 239 live routes identical (method, path, roles, handler, order); 14 added, all `/tally-agent` and `/tally-sync` |
| Agent `npm test` | 11 / 11 (the runner reports 12: it also counts `test/mocks.mjs`) |
| Frontend vitest / `tsc` / build | 106 files, 1171 tests / clean / OK |
| Deploy check | pre: all PASS on production itself (2026-11-23, read-only, the earlier package's identical check) and 26 PASS on a database rebuilt from `prod_schema_structure_2026-09-21.sql` + the 17 later migrations + the migration ledger with production's 34 rows (80 tables); post: 43 PASS after the ledger row (before it: one WARN naming B3) |
| Full procedure (§3 steps 1–9) from the archive, on a copy of production's code (`51256d7`) and that database, with a database password containing `'` `"` `#` `\` `;` and a space | backup, migration, schema check, ledger, `install_backend.sh` (result byte-identical to the release source), `install_frontend.sh` (142 copied, `verify-https` over a local web server, `index` refused while the live `index.html` differed, then switched), post-check from the installed script — all as expected |
| Script refusals (earlier package, same scripts) | `apply_migration.sh` refuses another file and a modified copy; `install_backend.sh` refuses a changed baseline file or an unexpected new file; `install_frontend.sh` refuses a file with other bytes, a missing expected file, a corrupted served file, a different live `index.html` or a missing asset — each changing nothing |
| Recommended before release | Run the 88 database suites on the PHP 8.2 + MariaDB 11.8 rehearsal stack |

**Not yet tested against a real TallyPrime** — only the simulator. The CA's scratch-company test (§3 step 10) is the first real test,
and Tally compatibility is not claimed until it passes.
