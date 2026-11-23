# Production state, read-only snapshot — 2026-11-23

Taken read-only from https://sadms.shop (app root `~/domains/sadms.shop`) on 2026-11-23, after P44 (2026-11-14) and before any
Tally sync deployment. Hashes and file names only: no credentials, no business data.

| File | Content |
|---|---|
| `backend_files.sha256` | sha256 of every live application file: `src/`, `bin/`, `scripts/` (`*.php`, `*.sh`, `*.json`) and `public_html/index.php` — 117 files. Backup copies (`*.bak*`, `*.orig`, `*.p4new*`, editor swap files) on the server are not source and are not listed |
| `public_html_assets.sha256` | sha256 of every file under `public_html/assets` (5855 files; old builds are kept on the server, plus a few historical patch files) |
| `index_html.sha256` | live `public_html/index.html` (`52346af6…`) |
| `schema_migrations.txt` | production's `schema_migrations` (file name, applied-at; two early rows have no timestamp) |

Compare with `sha256sum -c` from `apps/api-php` (backend) and the root of a build's `dist` (assets).
