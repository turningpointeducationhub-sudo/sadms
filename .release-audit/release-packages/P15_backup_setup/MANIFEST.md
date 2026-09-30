# P15 — Backup setup (off-server encrypted copies, alerts, retention, restore test)

**Status: PREPARED AND TESTED LOCALLY — NOT INSTALLED.** No production installation, schedule, account, e-mail,
upload or deletion. Production was inspected read-only (see `../BACKUP_PLAN_2026-09-27.md` §1–2). **INTERNAL.**

Design, storage calculation, alert coverage, restore location, key recovery and retention rules:
`../BACKUP_PLAN_2026-09-27.md`. Steps and the four owner questions: `SETUP_CHECKLIST.md`.

## Contents

| Path | Role |
|---|---|
| `files/install_on_server.sh` | creates `~/sadms-backup/`, installs scripts, downloads rclone v1.75.1 linux-amd64 and refuses it unless SHA-256 = `982b5aa772841168f8e380f139e9e787b2a105403e32b94da8676a0e1c0a13ab` (from rclone's published SHA256SUMS). No cron, no secrets, no deletion. |
| `files/sadms-backup/bin/common.sh` | config, logging, set verification (status + SHA-256 + gzip), ledger, PHP `mail()` alerts, monitor pings |
| `files/sadms-backup/bin/run_job.sh` | wrapper for every new cron job: timeout, heartbeat, e-mail + monitor "fail" on error, monitor success ping |
| `files/sadms-backup/bin/offsite_sync.sh` | verified encrypted upload of daily sets; guarded incremental uploads mirror with versions; Drive free-space check |
| `files/sadms-backup/bin/backup_health.sh` | result-based daily check (catches jobs that never started); `--digest` weekly summary |
| `files/sadms-backup/bin/selftest_versions.sh` | SYNTHETIC self-test: replaced + deleted photo recoverable from an older restore point, via the production mirror code, in its own remote area; never touches live uploads; deletes nothing remotely |
| `files/sadms-backup/bin/prune_backups.sh` | retention; disabled until `PRUNE_ENABLED`; dry run without `--apply`; verified-only; confined to dedicated locations |
| `files/sadms-backup/etc/backup.conf.example` | configuration template (owner fills alert addresses and ping URLs on the server) |
| `files/sadms-backup/etc/rclone.conf.TEMPLATE` | shape only — the real file is created interactively by the owner |
| `workstation/restore_test.sh` | monthly restore test on a workstation: download, decrypt, checksums, network-less DB restore, exact photo listing **and per-photo SHA-256 content check** |
| `workstation/connect_backup_drive.sh` | **guided Mac command** that connects Google Drive: owner's own sign-in client (hidden paste), browser approval, two encryption passwords the owner creates in a password manager, pasted twice into hidden prompts (never generated, shown or echoed); writes the server's rclone.conf over SSH stdin (no secrets in arguments, history, logs or Mac files); refuses if a connection exists or deletion is enabled; then tests the connection |
| `workstation/version_recovery_test.sh` | independent workstation check of the synthetic version self-test (SHA-256 of recovered originals) |
| `tests/run_server_tests.sh` | 46 checks, Linux container, stand-ins for Drive / mail / monitor |
| `tests/run_connect_tests.sh` | 20 checks, drives the guided command through a real terminal (expect), incl. no secret echoed, passwords obscured + recoverable, existing config untouched, stops |
| `tests/run_workstation_tests.sh` | 10 checks, macOS + Docker, incl. wrong key, tampered file, content mismatch, version recovery |
| `evidence/` | outputs of the final runs |

Unchanged and untouched: `scripts/backup_pod.sh` and its 21:30 cron job, the 18:45 attendance job, all existing
backup folders. P7's `backup_uploads.sh` (weekly full archive) is **superseded** by the incremental mirror (disk shared
by 8 sites; archives would grow to GBs).

## Verification (2026-09-28, synthetic data only)

* **Revision 2026-09-28b** (owner requirements: photo content checksums; older-restore-point recovery proof): `offsite_sync.sh` records SHA-256 of exactly the photos it verifies against the encrypted copy (sub-second cut-off); new `selftest_versions.sh` + `version_recovery_test.sh`; `restore_test.sh` checks every photo's SHA-256.
* Server scripts: **46/46** (`evidence/server_tests.txt`). Workstation: **10/10**
  (`evidence/workstation_tests.txt`, `evidence/restore_test_report_example.txt`).
* Defects found by the tests and fixed before packaging: (1) rclone `--max-delete` with `--backup-dir` stopped only
  after moving 50 files → replaced by a pre-check that changes nothing; (2) the restore test could query MariaDB's
  temporary init server → waits for the real server, requires table count = tables in the dump; (3) exact uploads
  state (path + size listing of the verified mirror) replaces totals; (4) the prune job no longer shares the off-site
  monitor check (its success ping could have hidden a missed off-site run).
* Test-bench note: Docker Desktop bind mounts keep whole-second file times; the stand-in Drive therefore lives inside
  the container (Google Drive keeps milliseconds).
* Not testable locally (proved only at installation): real Google Drive + OAuth (`drive.file`), Hostinger mail
  delivery, Healthchecks.io missed-ping alerting, the plan's disk/CPU limits (hPanel only).

## Rollback (after a future installation)

Remove the four hPanel cron lines → nothing runs. `~/sadms-backup/` can stay (inert) or be removed. Off-site copies
stay in the Drive until you delete them. Existing backups are never affected.

## Revision 2026-09-28c — guided connection (owner found the two-terminal procedure unworkable)

* rclone v1.75.1 itself warns that its shared Google Drive client "is being retired and will stop working during
  2026" → the setup now requires the owner's **own Google sign-in client** (Google Cloud, Desktop app, scope
  `drive.file`, app published "In production" so approval does not expire after 7 days).
* `connect_backup_drive.sh` replaces manual `rclone config`. Tested 12/12 (three runs, default /bin/bash 3.2).
  Defect found by the tests and fixed: `read -s` turns echo off only after the prompt is shown, so text pasted at
  that instant was echoed → echo is now disabled before each hidden prompt and restored on every exit.
* Alerts: `sadms.shop` has **no MX and no SPF** (public DNS), so e-mail from the server is best-effort;
  **Healthchecks.io is the primary alert channel** (fail signals + missed pings).

## Fix 2026-09-28 — guided connection hid rclone's error (owner's first attempt stopped after "Got code")
Reproduced with real rclone v1.75.1 and a fake client: after "Got code" rclone exits 2 and prints its usage when the
code exchange fails; the script's safety filter (`grep -viE 'token|secret|code='`) dropped the error line
("failed to get token: …") and the exit status was not checked. The owner's actual Google error was therefore never
shown or stored — **cause of that attempt not determinable**; evidence points to the code-exchange step.
Fixed: rclone messages are **redacted, not hidden** (pasted client values, URL queries, codes, tokens, long encoded
strings), the exit status and the error line are reported with a specific hint; pasted Client ID/secret are trimmed of
surrounding whitespace (which `read` preserved); a leftover sign-in helper on port 53682 is detected. Tests 17/17
(×3; new C6 real rclone error output, C7 whitespace, C8 unreadable output). No partial configuration existed.

## Revision 2026-09-29 — owner-created encryption passwords (second generated pair exposed)

* The owner exposed a second generated pair before confirming. Verified: no server rclone.conf / .new, no PRUNE_ENABLED, no cron entry, no Mac work folder, no running helper -> nothing encrypted or uploaded; pair discarded.
* `connect_backup_drive.sh` no longer generates or displays passwords. Order: client (hidden) -> two passwords created in the owner's password manager, each pasted twice (hidden; min 20 chars, no surrounding whitespace, 1 != 2; 3 tries each, stop before the browser) -> browser approval -> write + test. "Press Enter" pauses are also hidden and discard input.
* Tests 20/20 (sha f5c28b90… installed at ~/sadms-tools; previous copy kept as connect_backup_drive.sh.bak_rev28c_generated_pw). Mutation checks prove the leak assertions fail if a password is echoed or printed.
* Unchanged: no uploads except the connection-test file, nothing scheduled, deletion disabled.

## Revision 2026-09-29b — first real off-site run; Hostinger /dev/fd fixes; recovery command

* First real run (manual, 2026-09-28 19:33-20:03Z, exit 0): 18 daily sets 2026-09-10..27 + 1030 photos (331,483,492 B) uploaded; each cryptcheck-verified; ledger 19 VERIFIED / 0 FAILED. Independent re-check: 1030/1030 recorded source SHA-256 match server files; cryptcheck 1030 matching, 0 differences.
* BUG found live: the host has no /dev/fd, so `<(...)` failed; the >UPLOADS_MAX_DELETE guard counted 0 (fail-open). Harmless on that first run (empty mirror). prune_backups.sh used `< <(...)` too (would abort).
* Fix: temp files instead of process substitution; guard fails CLOSED on any listing error, and "not found" (rclone exit 3) is accepted as empty ONLY before the first VERIFIED mirror (on the host rclone reported an unreadable folder as exit 3).
* Installed on the server 2026-09-29: offsite_sync.sh 4ac64653…, prune_backups.sh 7716acac…; previous copies in ~/sadms-backup/backup_pre_devfd_20260928T204256Z/ (original + fix1_e3a7585d).
* Tests: server 49/49 in a container with /dev/fd removed (S0 lint, S6c new; original 39/47, fix 1 48/49); on-host isolated test 14/14 (tests/hostinger_failclosed_test.sh; old script shown to bypass the guard there).
* New `workstation/restore_check.sh` (installed at ~/sadms-tools): owner pastes client + both passwords hidden, browser approval, env-only rclone config, then restore_test.sh. Tests 11/11.
* Unchanged: PRUNE_ENABLED absent, no cron entries, Healthchecks URLs not yet set.
