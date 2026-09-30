# Deployment

Nothing is deployed by tooling — every release is a reviewed, hand-run procedure. Backend and frontend are deployed separately. Release packages with exact inventories, hashes, steps and rollbacks are in `.release-audit/release-packages/`.

## Frontend (static SPA → `public_html/`)
1. Build with the production API URL: `cd apps/web && VITE_API_URL=https://sadms.shop/api/v1 npm run build`. Never edit source cosmetically between the tested build and the deployed one; record `dist/index.html` sha256 and a per-file manifest.
2. Verify production still matches the assessed baseline (live index sha, backend `src/` hashes).
3. Back up the live `index.html` (`index.html.bak_before_<name>_<UTC ts>`, verify sha, mode 644) and confirm its assets remain.
4. Upload the **new hashed assets first** to `public_html/assets/` (rsync **without** `--delete`, `--ignore-existing`, explicit file list). Hashed names mean old and new builds coexist, so this is safe while users are online.
5. Verify every uploaded file's sha256 on the origin against the manifest; confirm the asset count grew by exactly the upload count.
6. Build the runtime dependency graph from the new entry chunk (static imports, dynamic imports and the preload map) and fetch every asset **through the public URL** twice (CDN warm-up): HTTP 200, JS/CSS MIME, sha256 match. (Hostinger serves JS as `application/x-javascript` — normal.)
7. Switch `index.html` **last**: upload as `index.html.new_<name>`, verify sha and mode 644, then `mv -f` over `index.html` (atomic on the same filesystem).
8. Immediately: public `GET /` returns the new sha (3×), graph re-walk, `GET /api/v1/auth/me` → 401. Owner authenticated QA for each role.
9. Keep all old assets and the index backup. **Rollback:** `cp -p index.html.bak_… index.html.rb && mv -f index.html.rb index.html`.

## Backend (`src/` outside the web root)
1. Fresh pull of production `src/` with hashes; diff against the package's "replaces" list (a package is only valid against its baseline).
2. Back up every file to be replaced (`cp -a` to a timestamped directory outside `public_html`) and, if the release touches the schema, take and verify a fresh DB dump.
3. Upload to staging names; `php -l` on the server (8.2.33); verify sha256 against `SHA256SUMS`; move into place. **`routes.php` is only ever patched by the package's own file** (built from the production baseline) — never copy the working tree's `routes.php` wholesale.
4. Read-only checks: unauthenticated probes return the expected 401/404 pattern; new route → 401, absent routes → 404; `error_log` quiet.
5. **Rollback:** restore the backed-up files. Data already written by a feature is not undone by a code rollback (see the package).

## Schema
See `docs/OPERATIONS.md` and `apps/api-php/database/MIGRATIONS.md`. Order: P2 before any code that reads the new objects.

## Do not
Deploy several unreleased phases together because they share a component; run migrations "to see"; create synthetic deliveries, returns, closures, payments or credit notes in production; enable a frontend control before its route exists; skip the backup.
