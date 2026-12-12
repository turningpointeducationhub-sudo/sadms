# Tally sync agent — deployment package

**Packaged 2026-12-12. Verified on the production versions (PHP 8.2.33, MariaDB 11.8.9). NOT deployed. Deployment
not authorised.** See `RELEASE_STATUS.md`.

The release posts SADMS invoices, credit notes, receipts and refunds into the CA's TallyPrime company, and cancels a
voucher there if SADMS later cancels it. A small agent on the office Tally PC does the posting. Design, accounting
mapping and the CA's checklist are in `docs/TALLY_SYNC.md`. Deploying it **sends nothing**: sync stays off until an
admin fills in the settings and turns it on.

Paths below are relative to this folder. The server's application root is `~/domains/sadms.shop`. The built files are
not stored in the repository. This folder keeps the records, the tools and `SHA256SUMS` for the whole bundle,
`TALLY_SYNC_AGENT_2026-11-21.zip` (§8). After unzipping, run `sha256sum -c SHA256SUMS`.

## 1. What ships

### Backend: 13 files (`backend/files/`, app-root-relative, listed in install order)
| File | Kind | sha256 |
|---|---|---|
| `src/Domain/TallyAgentTokens.php` | new | `7e56992fe2a242cb1e7c711dd3319f73a15b227272550bfa206156d9297f9b75` |
| `src/Domain/TallyBlocked.php` | new | `4dc2ea1e25a2e7bc3dbce3239ce6400a1a130fb8b85756f967e8f81a2849f7f7` |
| `src/Domain/TallyDocuments.php` | new | `2d72d5fd34b2ba47da7714b40f7a0722ff1ebaf2ee8e422e545aa0163d986796` |
| `src/Domain/TallyEntries.php` | new | `8737ce04d441406f8da431fc2e27dadf26afc78e4a5624a4dace8e79ef880aee` |
| `src/Domain/TallySyncPlanner.php` | new | `8fae2e0b62f287dd2854fec715e281b8f772ad089b304ee68dcfd7d9e2c0462a` |
| `src/Domain/TallySyncQueue.php` | new | `d73af3d409b391eddbe4c14720483ae5516e8ce928570fac1ad3026e7d0dac15` |
| `src/Domain/TallySyncSettings.php` | new | `16103a480bf71ff87764071df6a758899b81f6c6279f2b328cf3b5d0872b4d7e` |
| `src/Domain/TallyXml.php` | new | `5ccc2caf47c9c4f5c67c3eb9de37d37a327071311321961070d6c25fe33cbda4` |
| `src/Http/Controllers/TallyAgentController.php` | new | `4b373c31391125e00c76b5a12a64b474ea86d3f52953580a638d829a2f4dc22d` |
| `src/Http/Controllers/TallySyncController.php` | new | `1b870060ab719eb1154eb3bed923b1d72b88aef458f5f22e7741df71a352b6f9` |
| `src/Domain/CaSalesExportService.php` | changed | `b97236b98429e6b6b65d815234d55f8d2f46766c3177767f6d74598f42588052` |
| `src/Http/Controllers/CaSalesExportController.php` | changed | `946037291043da7378a695bdefa494d615d3ccd9b839a027bd34baa6478e1cc0` |
| `src/routes.php` | changed | `0b23032085b81590cf26f6e1b293da99b3eea8e5949b1111cdcb270cf717f740` |

**Live baselines of the 3 changed files** are the files the CA / Tally export release deployed on 2026-10-04 (hashes
in its `SHA256SUMS`, and equal to the repository baseline `a7c1a7b`). They are in `backend/baseline/`, listed in
`backend/EXPECTED_PRODUCTION_BASELINE.sha256`, with the exact differences in `backend/patches/*.diff`:

| File | Live sha256 | Change |
|---|---|---|
| `CaSalesExportService.php` | `31ab20fc…` | +57 −5: the CA export lists invoices the agent posted or queued and needs a separate acknowledgement |
| `CaSalesExportController.php` | `25b6108b…` | +1: passes that acknowledgement |
| `routes.php` | `9836e93c…` | +25: 14 routes under `/tally-agent` and `/tally-sync`, 2 `use` lines; the 208 existing routes are unchanged |

Each diff contains only this release's changes, so copying the whole files is safe for this baseline. The 10 new files
are absent on production. Nothing else on the server changes: `public_html/index.php`, `bin/`, `scripts/` and
`vendor/` stay as they are, and there is no new library. One PHP extension is newly needed: **zlib**. The stored XML
is compressed, and no live code needed zlib before. The preflight checks for it.

Two comments read "local build … not deployed": one in `routes.php` and one in the web app's `App.tsx`. As in the CA
release, they were left unchanged so the shipped files stay byte-identical to the tested ones.

### Database: 1 migration (`migrations/`)
| File | sha256 | Creates |
|---|---|---|
| `2026_11_21_tally_sync.sql` | `11686aa028d7096297d8f6a4dd30576ea1955715e834892eca2fe1bd86321d81` | `tally_sync_jobs`, `tally_sync_job_deps`, `tally_agent_tokens` |
| `2026_11_21_tally_sync.ROLLBACK.sql` | `6cbe26e2c57129f3291cc02d397683ca0e5c776be25c0fcfebef1f5c049720c5` | nothing: guidance only, drops nothing |

- **Additive:** three new tables, and no existing table, column or row changes. The sync's settings use the existing
  `settings` table (key `tally.sync`).
- **Re-runnable:** it is `CREATE TABLE IF NOT EXISTS` only; running it again is a no-op that keeps rows.
- **Expected production state:** none of the three tables exists, and the file is not in `schema_migrations`.

### Frontend: `frontend/dist/` (154 files)
- **`index.html`** is `a1097e160b775731810388ba29b77390d105f8d0cedd50866e3176d6926cfbb8`, with entry
  `assets/index-5zAdLnfN.js` and `assets/index-51g-AVTr.css`. The live `index.html` is `67e03b42…`
  (`frontend/EXPECTED_PRODUCTION_INDEX.sha256`).
- **Upload** the 127 new names in `frontend/UPLOAD_LIST_new_assets.txt` (63 JS, 63 source maps, 1 CSS). None of them
  is in the live build recorded on 2026-10-04. The preflight confirms this on the server.
- **Already on the server:** the 26 names in `frontend/ALREADY_ON_SERVER_not_uploaded.txt`. 23 are byte-identical to
  the live files. The other 3 are the source maps of the `query`, `react` and `xlsx` chunks: their JavaScript is
  identical to the live files, but the maps are not. Keep the server's copies, and never upload or overwrite any of
  the 26.
- **Built from** a clean checkout of the release commit: `npm ci --ignore-scripts`, then in `apps/web`
  `VITE_API_URL=https://sadms.shop/api/v1 npx vite build` (Vite 6.4.3, Node.js 22.23.5). A rebuild is byte-identical.
  Source maps hold relative paths only.
- **Source changes:** `frontend/release_source_vs_repo_baseline.diff`. `App.tsx` adds the `/tally-sync` route (Super
  Admin), `AppShell.tsx` adds the nav entry, `CaTallyExportPage.tsx` adds the agent warning, and `TallySyncPage.tsx`
  is new. In the compiled build, the only source modules that differ from the baseline are these 4 files and 3 icons
  the new screen uses. The other 722 modules are identical (§7). Other chunk files get new names only because the
  bundler renames and regroups shared code.
- **One more intended change, the sign-in placeholder.** The repository baseline equals the live source except for
  `LoginPage.tsx` (see `REPOSITORY_NOTES.md`). The live login page still shows a phone number that matched a deleted
  production record. The repository has "Enter your email or mobile number" instead, so any build from the repository
  ships that text. This is the change `REPOSITORY_NOTES.md` says the next frontend deployment will make.

### Agent: `agent/SADMS-Tally-Agent-1.0.0-win-x64.zip`
- `f7f48c746dbbb9e444e7dc7f565717272bc1218073c484af437986bc9bb8771f`, 39,766,225 bytes. It is built by
  `npm run package` in `tools/tally-agent` from commit `de27c8b`.
- It contains agent 1.0.0 and **Node.js v26.15.0**, the official Windows x64 build, checked against nodejs.org's signed
  `SHASUMS256.txt`. The office PC needs nothing else installed.
- `agent/BUILD-INFO.txt` and the zip's own file list `agent/SHA256SUMS.txt` are kept here.
- It goes on the office PC, never on the server (§5, and the agent's `README.md` inside the zip).

### Tools (`tools/`): every one was run end to end on a production copy (§7)
| Tool | What it does |
|---|---|
| `preflight.sh` | Read-only. Checks package integrity, the live baselines, that the new files are absent, the live `index.html`, the asset lists against the server, then runs the deploy check with `--phase=pre` |
| `backup_before_release.sh` | Writes `~/sadms_release_backups/pre_tallysync_<UTC>/` (mode 700). It holds a full database dump (`--single-transaction --hex-blob`, checked with `gzip -t` and for mysqldump's "Dump completed" line), a `src/` tarball, the 3 files to be replaced, `index.html`, a `public_html` checksum list and a verified `BACKUP_SHA256SUMS` |
| `apply_migration.sh` | Applies the one migration, and only if its sha256 is the release's. `--record-ledger` writes the `schema_migrations` row only after the deploy check passes |
| `tally_sync_deploy_check.php` | Read-only, SELECT only. `--phase=pre` checks the PHP version and extensions, the 168 existing columns the release relies on with their production types, and that the new foreign keys and the settings key will work. `--phase=post` checks the 3 tables column by column, plus keys, foreign keys, the ledger and the rows |

The database settings come from the server's `.env`, through the application's own `Config` class. They reach
`mysql` and `mysqldump` in a mode-600 file that is deleted on exit. The password is never printed and never put on a
command line.

Also included: `checks/DEPLOY_CHECKS.sql`, the manual SQL equivalents plus monitoring (C) and pre-rollback (D)
queries, and `evidence/`, the test logs behind §7.

## 2. Ordering rules
- **Migration before any new PHP.** The new code needs the tables. The new CA export service still works without
  them, but it must see them to warn about agent invoices.
- **Backend before frontend.** The new screen calls the new routes. The old frontend never calls them, so it keeps
  working throughout.
- **Within the backend:** install in the `DEPLOY_FILES.sha256` order. That is the 10 new files, then
  `CaSalesExportService.php`, then `CaSalesExportController.php` (it passes the service's new optional argument), then
  **`routes.php` last**. Install each by staged copy plus atomic `mv`, at least 5 s apart (opcache revalidates every
  2 s).
- **`index.html` last.** Upload the new assets first, never overwrite an existing one, then rename `index.html` in
  atomically.
- **The agent last**, on the office PC, after the CA's scratch-company check (§5).

## 3. Procedure (only after the owner authorises)
Copy the bundle to the server, e.g. to `~/release_staging/TALLY_SYNC_AGENT_2026-11-21/` (mode 700), `cd` there and
set the two names the commands use:
```bash
APP=~/domains/sadms.shop; PKG=~/release_staging/TALLY_SYNC_AGENT_2026-11-21
```
1. **Integrity:** `sha256sum -c SHA256SUMS` must show every file OK. Its own sha256 must equal that of the repository
   copy of `SHA256SUMS`.
2. **Preflight (read-only):** `bash tools/preflight.sh` must end with `PREFLIGHT OK`. **Stop on any FAIL.** A FAIL means
   production changed since packaging, or the package is damaged.
3. **Backup:** `bash tools/backup_before_release.sh`. Record the printed folder in the deployment log.
4. **Migration:** run `bash tools/apply_migration.sh`, then
   `php tools/tally_sync_deploy_check.php --app="$APP" --phase=post`. It must show no FAIL; only the ledger line may
   be WARN. **Stop on any FAIL.** The old code ignores the new tables, so
   stopping here is safe.
5. **Ledger:** `bash tools/apply_migration.sh --record-ledger`.
6. **Backend:** stage the 13 files next to `src/` (same disk, so `mv` is an atomic rename), give them the live files'
   permissions, and check them. This must print `staged: ok`, after 13 `OK` lines and 13 clean `php -l` lines:
   ```bash
   STAGE="$APP/.release_stage_tallysync"; STAGED=; FILES=$(awk '{print $2}' "$PKG/backend/DEPLOY_FILES.sha256")
   mkdir -p "$STAGE" && (cd "$PKG/backend/files" && cp --parents $FILES "$STAGE/") && chmod --reference="$APP/src/routes.php" $(find "$STAGE" -type f)
   (cd "$STAGE" && sha256sum -c "$PKG/backend/DEPLOY_FILES.sha256" && for f in $FILES; do php -l "$f" || exit 1; done) && STAGED=ok
   echo "staged: ${STAGED:-NOT OK - stop here}"
   ```
   Then install them in order, 6 s apart, and **record the time `routes.php` goes live (UTC)**. The loop does
   nothing unless the check above printed `staged: ok`, and it stops at the first failure:
   ```bash
   [ "$STAGED" = ok ] && for f in $FILES; do
     mv -f "$STAGE/$f" "$APP/$f" && echo "$(date -u +%H:%M:%SZ) $f" && sleep 6 || break
   done
   find "$STAGE" -depth -type d -empty -delete
   ```
7. **Frontend:** upload the new assets without overwriting anything, give them the permissions of the live
   `index.html`, and check that every new JS and CSS file is served byte-identical over HTTPS. This must print
   `served differently: 0`:
   ```bash
   cd "$PKG" && BAD=0
   while read -r p; do [ -e "$APP/public_html/$p" ] || cp "frontend/dist/$p" "$APP/public_html/$p"; done < frontend/UPLOAD_LIST_new_assets.txt
   chmod --reference="$APP/public_html/index.html" $(sed "s#^#$APP/public_html/#" frontend/UPLOAD_LIST_new_assets.txt)
   for p in $(grep -v '\.map$' frontend/UPLOAD_LIST_new_assets.txt); do
     [ "$(curl -fsS "https://sadms.shop/$p" | sha256sum | cut -c1-64)" = "$(sha256sum < "frontend/dist/$p" | cut -c1-64)" ] || { echo "MISMATCH $p"; BAD=$((BAD+1)); }
   done; echo "served differently: $BAD"
   ```
   Then rename `index.html` in. This does nothing unless the count above is 0:
   ```bash
   [ "$BAD" = 0 ] && cp frontend/dist/index.html "$APP/public_html/.index.html.tallysync" \
     && chmod --reference="$APP/public_html/index.html" "$APP/public_html/.index.html.tallysync" \
     && mv -f "$APP/public_html/.index.html.tallysync" "$APP/public_html/index.html" && date -u
   ```

## 4. Post-deployment checks (read-only)
**Create no test orders, invoices, payments, sync jobs or agent tokens in production.**
- **Files:** `(cd "$APP" && sha256sum -c "$PKG/backend/DEPLOY_FILES.sha256")` shows 13 OK. `index.html` is
  `a1097e16…`. `/`, `/login`, `/tally-sync` and every asset the new `index.html` references return 200.
- **Routes registered:** this returns **401 `AGENT_TOKEN_INVALID`**:
  `curl -s -X POST https://sadms.shop/api/v1/tally-agent/poll -H 'Content-Type: application/json' -d '{}'`.
  Unauthenticated `GET /api/v1/tally-sync/status` returns **401**. An existing non-admin account (never create one)
  gets **403**.
- **Screen:** sign in as Super Admin and open **Tally Sync**. It shows sync off and the agent "Not set up yet".
  **CA / Tally Export** still previews 21 columns and shows no agent warning, because nothing is queued.
- **Database:** `php tools/tally_sync_deploy_check.php --app="$APP" --phase=post` shows no FAIL and no WARN. The three
  tables are empty (`DEPLOY_CHECKS.sql` B5).
- **Logs:** no new PHP errors around `/tally-sync`, `/tally-agent` or `/ca-export`.

## 5. Going live (owner and CA; no deployment step)
1. **Settings:** on the Tally Sync screen, enter the Tally company name, ledger names, voucher types and start date.
   Leave sync **off**.
2. **CA scratch-company check:** run the checklist in `docs/TALLY_SYNC.md` in a copy of the company. Use the two
   test files on the Tally Sync screen (downloading them changes nothing), or the agent pointed at the copy. It must
   pass before sync is turned on for the real company, and that includes item 9: importing the same vouchers twice
   creates no duplicates. Tally compatibility is not claimed until then.
3. **Agent token:** create it on the screen. It is shown once.
4. **Office PC** (64-bit Windows 10 or 11):
   - Copy `SADMS-Tally-Agent-1.0.0-win-x64.zip` there and check it in PowerShell:
     `Get-FileHash .\SADMS-Tally-Agent-1.0.0-win-x64.zip` must print
     `F7F48C746DBBB9E444E7DC7F565717272BC1218073C484AF437986BC9BB8771F`.
   - Then follow the README inside it: unblock, Extract All to `C:\`, switch on TallyPrime's XML port, save the
     `config.json` the screen shows, run `check-setup.cmd`, then `install-autostart.cmd`.
5. **Turn sync on.** Set the start date to the day after the last invoice the CA already has in Tally. Watch the first
   vouchers arrive on the screen, and stop sending CA Excel files for those dates.

## 6. Rollback (data-preserving)
**Never drop or empty `tally_sync_jobs`, `tally_sync_job_deps` or `tally_agent_tokens`.** The SYNCED rows are the only
record of what the agent posted into Tally, with the exact XML and TallyPrime's answer. Without them, a re-release
would post the same vouchers again. No rollback needs a schema change, because the old code ignores these tables.
Before any code rollback once sync has been on, run `DEPLOY_CHECKS.sql` section D and keep the output.

| Problem | Action | Effect |
|---|---|---|
| Agent sending something wrong | On the Tally Sync screen, turn sync off, or revoke the token. On the PC, run `uninstall-autostart.cmd` | Immediate, no deployment. Nothing more reaches Tally |
| Frontend only | Restore `index.html` from the backup (`67e03b42…`); its assets are still on the server | Tally Sync screen and CA warning disappear; nothing else changes |
| Tally Sync screen or agent API | Restore the backup `routes.php` (removes the 14 routes); leave everything else | The agent is refused; queued work waits in the table |
| CA export misbehaving | Restore the backup `CaSalesExportController.php`, then `CaSalesExportService.php` | The CA export works as before, without the agent warning. **While sync is on, that warning is what stops the same invoice reaching Tally twice: turn sync off first** |
| Full code restore | Restore `routes.php` first, then the two CA export files, then remove the 10 new files | As before the release; the tables stay |

## 7. Verification summary (2026-12-12)
**Production versions** (PHP **8.2.33** built from the php-src tag; MariaDB **11.8.9** container with READ-COMMITTED
and a 1 GB `max_allowed_packet`, as in production):
- **Suites** (`evidence/rehearsal_test_*.log`): `test_tally_sync.php` **44/44**, `test_ca_sales_export.php`
  **46/46**. `test_tally_sync_agent_e2e.php` **6/6**: the real `public_html/index.php` and the agent unpacked from the
  office zip, run on Node.js 26.15.0, sync through a fake TallyPrime over HTTP.
- **Whole backend runner, baseline `a7c1a7b` against the release** (`evidence/full_suite_wt-*.log`): identical outcome
  for every existing suite. 4 pass in both. 73 fail in both with identical messages; each needs a pre-provisioned
  throwaway test database that is not available here. The release adds 2 passing suites and 4 passing CA checks.
  `php -l` is clean on all 13 files.
- **Migration on the production structure** (`prod_schema_structure_2026-09-21.sql` plus every migration since,
  64 tables; `evidence/migration_on_production_structure.log`):
  - It applies cleanly, a second run changes nothing, and no existing column or index changes.
  - The result is InnoDB / `utf8mb4_unicode_ci`, with the 4 foreign keys and the keys as designed.
- **Existing columns** (`evidence/schema_columns_vs_production.log`): all 168 existing columns of the schema the
  release's tests run on exist in production. The deploy check lists every one of them with its production type.
  4 types differ from the test schema, all harmlessly: `audit_logs.entity_id` and `audit_logs.changes` are wider in
  production, and the release's code never reads `orders.payment_status` or `users.role`.
- **Server procedure rehearsal** (`evidence/deploy_tools_rehearsal.log`), on a fake production with the `a7c1a7b`
  application files, the production structure and a database password with `#`, `"`, `\`, a space, `;` and `$`:
  - **Run, in order:** preflight, backup, migration twice, post check, ledger twice, then the backend and frontend
    commands of §3 steps 6 and 7 taken from this README and run as written (only the HTTPS check pointed at a local
    server), then HTTP checks.
  - **Install results:** the files went live one by one with `routes.php` last. They kept the live files' permissions,
    every uploaded JS and CSS file was served byte-identical, and no staging or temporary file was left.
  - **Results:** the backup dump restores with the same table count and checksums. The post check shows 36 PASS. The
    poll without a token returns 401 `AGENT_TOKEN_INVALID`, and the 3 anonymous admin routes return 401. Deploying
    queued nothing.
  - **Negative controls, all caught:**
    - a changed live `routes.php`
    - a missing column and a changed type
    - the post check run before migrating
    - a wrong new-table column and a missing unique key
    - a tampered migration
    - a damaged package
    - a wrong `--app`
    - a ledger write while the check fails
    - the §3 commands with a damaged backend file, or with a file that fails `php -l`: nothing is installed
    - the §3 commands when the new assets are not served: `index.html` is left as it was
  - **0 unexpected outcomes.** No credentials file was left behind, and the password appeared in no output.
- **Frontend, release tree** (`evidence/frontend_*.log`): `tsc` clean, vitest **84 files / 924 tests**. The build
  reproduces byte-for-byte, and a source-module comparison against the baseline build shows only the 4 files and
  3 icons above. The build contains no absolute paths. "localhost" appears only in two library fallbacks and in the agent's example config
  (`tallyUrl: http://localhost:9000`, the PC's own TallyPrime).
- **Agent zip** (`evidence/agent_*.log`):
  - The package check passes (all 19 files match the inner `SHA256SUMS.txt`), and `unzip -t` is clean.
  - `node --test` passes 19 of 19 on Node.js 22.23.5 and on 26.15.0: 11 agent tests, 7 packaging tests and the
    shared mocks file.
  - `node.exe` equals the pinned hash, and its Authenticode signature (OpenJS Foundation) is intact.
  - The launchers are CRLF and ASCII.
  - Unpacked, the agent runs `--version` and `--check`.
- **Not done here:**
  - the Windows launchers and `node.exe` were not run on Windows (none here; Wine crashes). `check-setup.cmd` is the
    first check on the PC.
  - nothing was sent to a real TallyPrime (that is the CA's checklist).
  - the production read-only preflight (step 2) has not been run, because there is no production access from here.
  - the full backend regression needs the developer machine's pre-provisioned test databases.

## 8. The bundle
`TALLY_SYNC_AGENT_2026-11-21.zip` unpacks to this folder with the built files added: `backend/files/`,
`backend/baseline/`, `migrations/`, `frontend/dist/`, `agent/*.zip` and `evidence/`. The repository keeps everything
else, plus `SHA256SUMS` for the whole bundle. `assemble_bundle.sh` rebuilds the bundle from git, a clean frontend build
and the office zip. It also rewrites the build-dependent records here, and it refuses a dirty tree. It cross-checks the
3 baselines against the CA release's deployed hashes and each reused asset against the live build.
