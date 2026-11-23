# P28D1 — installation log (sadms.shop server, staging folder only)

**Owner approval (2026-10-23, in chat):** "I approve installing P28D1_ROLLBACK_GUARD_2026-10-23 on the sadms.shop server as
described in MANIFEST §A." Replace only `~/release_staging/P28D_LOADING_CONFIRMATION_2026-10-22/tools/9_rollback.sh`; expected
original 4a49b89b…, approved guarded version ad1a30e6…, approved installer 447b070e…; dry run, then `--apply` only if the original
matches; run only the guarded tool's `--check` (no rollback, no `--later-releases-rolled-back`); no application, public_html,
database, schema or setting change; P29a not deployed; coupgrade.com and the CRM untouched.

| Step | Time (UTC, 2026-10-23) | Result |
|---|---|---|
| Local verification | 04:35 | P28D1 package 10/10 checksums OK; the three approved hashes in the files and in MANIFEST §A |
| Exclusive production access | 04:36 | confirmed by the P29 session (off sadms-hostinger; its local 3324 rehearsal unaffected) |
| Fingerprint before (read-only) | 04:36:44 | `fingerprint_before.txt` — src 150 files 6c0967be…, public_html 3c733338…, index 97b00049 (P29), schema 18e69eb0…, 4 triggers, data checksums ab58fa68…, control 2026-10-18 04:40:03.111 / ACTIVE / DISABLED / gate 2026-10-22 19:19:15.725, P28d records 0, bypass windows 0, ledger 33; **staged tool 4a49b89b… (= expected original), mode 700** |
| Upload | 04:37:06 | `~/release_staging/P28D1_ROLLBACK_GUARD_2026-10-23/` (umask 077, mode 700); **10/10 checksums OK on the server**; no `._*`; SHA256SUMS a546f18b…, installer 447b070e…, guarded tool ad1a30e6…, original copy 4a49b89b… |
| Dry run | 04:37:11 | "WOULD INSTALL guarded tools/9_rollback.sh (ad1a30e6…) over the original (4a49b89b…)"; nothing changed |
| `--apply` | 04:37:19 | **INSTALLED** guarded `tools/9_rollback.sh` **ad1a30e65446bba95215542b2905e0485b65538b006a7fffe3788a43ee06bce0** (mode 700, as the original) |
| Original kept | 04:37:19 | `~/release_staging/P28D_LOADING_CONFIRMATION_2026-10-22/tools/9_rollback.sh.superseded_by_P28D1` (4a49b89b…, bytes and date unchanged) and `~/release_staging/_P28D1_superseded_tools/9_rollback.sh.original` + `SUPERSEDED.sha256` (verified OK); note `tools/TOOLS_CHANGED_BY_P28D1.txt` |
| Guarded `--check` (read-only, no override) | 04:37:19 | P28d records 0 → **REFUSED, exit 7**: release backups newer than `pre_p28d_20261022_191836Z` exist (`pre_p29_20261022_201917Z`, `pre_p29_20261022_204929Z`) — "roll that release back with its own rollback first". No rollback run |
| Fingerprint after (read-only) | 04:37:26 | `fingerprint_after.txt` — **src, public_html, index.html, schema, triggers, data checksums, control row, P28d records, bypass windows, ledger and backups identical**; the only differences are in staging: the staged tool hash, the two new files beside it, and the two new staging folders |

**No incident.** Undo, if ever wanted: `bash tools/1_install_guarded_rollback.sh ~/sadms_release_backups/pre_p28d_20261022_191836Z --restore`.
The staged P28d package's SHA256SUMS still lists the original for `tools/9_rollback.sh` (recorded in the note file).
Rollback order on the server now: the newest release's own rollback first (P29a's if it is ever installed, then P29's), then P28d's
guarded rollback with `--later-releases-rolled-back` — which still refuses unless the live server is exactly P28d on P28c with no
P28d record. (P29 reports that P29a's rollback would move its backup into `~/sadms_release_backups/rolled_back/`; the guard looks
only at `~/sadms_release_backups/pre_*` for newer backups, and its file/index/ledger checks apply regardless.)
