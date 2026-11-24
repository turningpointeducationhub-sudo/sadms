# P26 — DEPLOYED 2026-10-12 (UTC) / 2026-10-13 (IST)

The owner gave approval in the exact MANIFEST §A wording, confirmed in their own words. P26 started only after P25
was deployed and fully verified. Conditions as for P25: live baseline re-checked first, no production test
transactions, no historical records changed, historical investigation not approved.

**Result: SUCCESS.**
- No rollback was needed.
- No migration, no business data changed, and no production test transactions.
- coupgrade.com was not touched.

| Step | UTC | Result |
|---|---|---|
| Live baseline, read-only | 19:06 | `src/` differs from P24 only in P25's two controllers at their package hashes (ad154db4…, 16f6f73f…); `public_html/index.php` 52bb17d4… (P25); `index.html` 77d24c99… |
| Upload | 19:06 | `~/release_staging/P26_STOCK_DELIVERY_G2_S5_L02_2026-10-12/` (mode 700); 208/208 checksums OK on the server |
| Preflight | 19:06:54 | **ALL PASS** (INFO: P25 installed in exactly its packaged form, accepted; 60 new assets, 0 clashes; 0 cancelled orders with pending returns; 0 DISPATCHED orders with a recorded attempt) |
| Backup | 19:07:11 | `~/sadms_release_backups/pre_p26_20261012_190711Z/` (mode 700): DB dump ("Dump completed", gzip OK), `src.tar.gz`, `replaced_files/` (five baseline files), `index.html.bak_before_p26` (77d24c99…), public_html checksum list, business counts; BACKUP_SHA256SUMS OK |
| Backend | 19:07:19 | OrderService **1227d3dd…**, DeliveryReconciliationService **2cf8b9dd…**, VehiclePlanService **e906d89f…**, DeliveryReturnService **a08eaf1a…**, ProductController **6fbc43f7…**, by atomic rename, each `php -l` clean |
| Frontend | 19:07:19–20 | 60 assets added, 18 already identical, none overwritten; `index.html` 77d24c99… → **8d4902b0…** |
| Server check | 19:07:20 | **ALL PASS**: only the five files changed (P25 accepted); entry assets present; no public_html file removed; counts unchanged; ledger 30 |
| Anonymous web | 19:07:31 | `/` and `/login` serve 8d4902b0…; **all 78 package assets** served with package hashes; `/auth/me`, `/orders`, `/products`, `/vehicle-plans` 401; POST stock / returns / close-remaining / release-for-replan 401 without sign-in; all 8 P25+P26 files at package hashes; no error log written since deployment |

**Not verified by me (needs a signed-in session):** see `POST_DEPLOY_CHECKLIST.md`.

**Rollback** (if ever needed): `bash tools/9_rollback.sh ~/sadms_release_backups/pre_p26_20261012_190711Z`. It restores
`index.html` (77d24c99…) first, then the five backend files. There is no database step. Closures, releases and
movements made meanwhile stay; they are valid under P24. The new assets stay on disk. Rolling back P26 leaves P25
in place (rehearsed).

The staging copy is kept, mode 700. `SHA256SUMS` covers the package as uploaded; `evidence/deployment/` was added
afterwards.
