# P28b1 — deployment log (sadms.shop)

**Owner approval (2026-10-19):** "I approve deployment of P28B1_TRIP_PRODUCT_STATUS_LABEL_2026-10-19 to sadms.shop as
described in MANIFEST §A: frontend index.html 33272093 → 173bf5e7." Frontend only. coupgrade.com and the CRM untouched;
no production test transaction; no backend file, migration, record or P28b setting changed.

| Step | Time (UTC, 2026-10-19) | Result |
|---|---|---|
| Upload | 03:24:30 | `~/release_staging/P28B1_TRIP_PRODUCT_STATUS_LABEL_2026-10-19/` (mode 700, umask 077); 186/186 checksums OK; no `._*` files |
| 1 Preflight (read-only, fresh) | 03:24:37 | ALL PASS — src/ = deployed P28b (99, 0 differences), index.php 52bb17d4, index.html 33272093, 63 new assets / 0 clashes, M12 present, control 2026-10-18 04:40:03.111 / ACTIVE / DISABLED; P28b records 0 / 0, ledger 31 |
| 2 Backup | 03:24:44–57 | `~/sadms_release_backups/pre_p28b1_20261019_032444Z/` — BACKUP_SHA256SUMS 4/4 OK (re-verified), index.html 33272093, public_html + src hash lists, read-only P28b DB snapshot |
| 3 Install | 03:25:04 | 63 assets added, 17 identical; index.html 33272093 → **173bf5e7** last; homepage 200 |
| 4 Server check | 03:25:15 | ALL PASS — 81/81 package files = package, **all mode 644**, web-readable, no leftovers, nothing removed/changed in public_html, index.php unchanged, **src/ unchanged (P28b)**, **ledger 31, M12, control row + log, P28b records unchanged**; **HTTP / 200 = 173bf5e7; 65 entry/new files 200 with the package's bytes**; trip API 401 |

No incident; rollback not needed. Rollback if ever required: `bash tools/9_rollback_frontend.sh ~/sadms_release_backups/pre_p28b1_20261019_032444Z`
(restores index.html 33272093 only). Pending: owner look-only checks (`POST_DEPLOY_CHECKLIST.md`); genuine receipt posting
and stock effect remain pending until a real physical return (P28b item 8).

## Post-deployment checks (owner, look only)

| # | Check | Result | By |
|---|---|---|---|
| 1, 2 | Desktop product-row labels (VP/00018 "Awaiting return"; "Trip in progress"; "Delivered") | **Passed** — owner confirmed the P28b1 labels display correctly on desktop | Owner, 2026-10-19 |
| 6 | Phone product cards, same labels | **Passed** — owner confirmed correct display on phone | Owner, 2026-10-19 |
| 3 | "Resolved" with tooltip on a completed, fully recorded trip | **Pending** — not confirmed (likely no such trip yet: 0 P28b receipts) | — |
| 4 | Print / Save PDF note and wording | **Pending** — not confirmed | — |
| 5 | Excel unchanged (known wording difference) | **Pending** — not confirmed | — |
| P28b 8 | Genuine receipt posting and stock effect | **Pending** until a real physical return; no production test transaction | — |
