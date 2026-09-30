# SADMS backup plan (revised 2026-09-28)

**Status: prepared and tested LOCALLY (`P15_backup_setup/`). Nothing installed, scheduled, purchased, e-mailed,
uploaded or deleted on production.** Production was only inspected read-only. **INTERNAL — do not publish.**

## 1. What exists today (read-only, 2026-09-27; server clock = UTC)

| Item | Finding |
|---|---|
| **Existing schedule** | hPanel Cron Jobs (the only scheduler: `crontab` is not available over SSH). Two jobs, identified from Hostinger's per-job logs in `~/.logs/`: `cronjob_ixdpQGCBUD` = **`backup_pod.sh`, daily 21:30 UTC** (every run 2026-09-10→09-26 started 21:30:01–02); `cronjob_vaDCB6AQbE` = attendance finalization, daily 18:45 UTC. Neither is changed by this plan. |
| Daily DB + delivery proofs | `backup_pod.sh`: consistent `mysqldump` + tar of `storage/pod_evidence` + SHA-256 manifest → `~/backups/pod_automated/<date>/`. 17 sets, all `status=SUCCESS`. |
| Uploads (photos) | `public_html/uploads`: **327 MB, 1,011 files, not backed up.** |
| Off-server copy · alerts · retention · restore test | **None.** (`~/.msmtprc` exists but `msmtp` is not installed; PHP `mail()` works through Hostinger's `hsendmail` and is used by the account's other sites — its log shows hand-off, not delivery.) |
| Other backups (preserved, never touched by P15) | `~/sadms_release_backups` 2.8 GB · `~/backups/*` deployment folders ≈570 MB · `domains/sadms.shop/public_html.bak_*` + `domains/sadms.shop/backups` ≈2 GB |

## 2. Hosting limits — verified vs. not verifiable

| Check | Result |
|---|---|
| Account shape | **8 websites share this account** (≈22 GB, 360,318 files in total). Disk and file-count quotas are enforced per user (`usrquota`), but the **plan's limits are not readable over SSH** — visible only in hPanel → Resource usage. |
| Can a program in the home folder run? | Yes — home is mounted `nosuid`, **not** `noexec`; x86_64. |
| rclone | Not installed. The official static binary (v1.75.1, 64-bit Linux) needs no root; its published SHA-256 is pinned in the installer. Tested locally on Linux (arm64 build of the same version). |
| Encryption | rclone "crypt": file contents XSalsa20-Poly1305 (authenticated), file and folder names AES-256 (EME), keys derived (scrypt) from two operator passwords — tested; `gpg` 2.3.3 also present, not needed. *(Corrected 2026-09-28: earlier text said "AES-256 + authentication".)* |
| Network | HTTPS to `googleapis.com`, `downloads.rclone.org` and `hc-ping.com` reachable. |
| CPU / memory / time | CloudLinux (LVE) limits apply but are not readable over SSH. Shell limits: CPU time unlimited, 8,192 open files. Jobs run light (2 transfers, 8 MB buffers) with a 90-minute timeout. |
| Tools used by the scripts | bash 5.1, GNU find/date/stat, `timeout`, `flock`, `realpath`, `sha256sum`, `unzip`, `curl`, PHP 8.2 — all present. |
| **Uploads backup method** | A weekly full uploads archive (the earlier P7 idea) is **replaced**: a 327 MB archive now, ~0.8–3.8 GB each within a year, on a disk shared by 8 sites, re-uploaded in full every week. Instead an **incremental encrypted mirror** reads the live folder directly — **no extra local copy**, only new/changed photos are sent. |

## 3. Storage — current source size vs. retained backup size

Measured: DB 41.8 MB live → **2.76 MB** per compressed dump; delivery proofs 0.57 MB (5 files) → 0.56 MB archive;
uploads **327 MB** (photos do not compress: 324 MB as .tar.gz). DB dump growth observed: +97 KB/day (1.21 → 2.76 MB
in 16 days). Uploads growth: +40 MB in August, **+287 MB in September** — so two scenarios below.

Retention = **35 daily + 12 monthly** restore points (47).

| | Now | In 12 months, low uploads growth (+40 MB/month) | In 12 months, high (+287 MB/month) |
|---|---|---|---|
| **A. Full copy of everything at every point** (DB + proofs + uploads × 47) | **15.4 GB** | ≈ 36 GB | ≈ 150 GB |
| **B. Recommended / implemented**: DB + proofs full × 47, uploads incremental mirror + changed/deleted files kept 365 days (assumed +10%) | **≈ 0.52 GB** | ≈ 2.4 GB | ≈ 5.7 GB |
| Server disk added by B (14 verified daily sets + the rclone program ≈ 85 MB) | ≈ 0.13 GB | ≈ 0.6 GB | ≈ 0.6 GB |

B still gives a restore point for every one of the last 35 days and each month for 12 months: the database/proofs
as full sets; photos as the mirror plus every version replaced or deleted in the last 365 days.

**Google Drive free space is not assumed.** A free Google account has 15 GB shared with Gmail and Photos. The
off-site job reads the Drive's free space before every run and **refuses to upload** if it is below the configured
minimum plus the worst-case upload; the daily health check alerts when free space drops below the minimum. If the
chosen account is short of space, the options are a dedicated account or a paid Google One plan (Google's current
price list applies — nothing is bought as part of this work).

## 4. Recommended setup (implemented in `P15_backup_setup/`)

| When (UTC, hPanel Cron Jobs) | Job | Does |
|---|---|---|
| 21:30 daily | `backup_pod.sh` (**existing, unchanged**) | DB + proofs set with checksum manifest |
| 22:15 daily | `run_job.sh offsite … offsite_sync.sh` | checks each unsent set locally (status, SHA-256, gzip), uploads it encrypted, verifies the upload by decrypted hash (`cryptcheck`), records it VERIFIED; then mirrors uploads (guarded: stops **before changing anything** if more than 50 files would disappear) and verifies them |
| 22:45 daily | `run_job.sh prune … prune_backups.sh --apply` | **does nothing until enabled** (§8); its own optional monitor check — never shares the off-site one |
| 23:30 daily | `run_job.sh health … backup_health.sh` | independent result check (§5) |
| Mon 07:00 | `backup_health.sh --digest` | weekly "all OK / problems" e-mail |

## 5. Alerts — what detects what

| Failure | Detected by | Alert path |
|---|---|---|
| A job **fails** (error, bad checksum, upload/verify error, Drive full, mass-deletion guard) or **hangs** (timeout) | `run_job.sh` (non-zero exit) | e-mail via the account's PHP mail **and** a "fail" signal to the external monitor |
| A job **never starts** (cron entry removed/disabled, 21:30 backup did not run) | `backup_health.sh` at 23:30 checks the *results*: today's DB set exists and verifies, the off-site job's heartbeat is from today, today's set and uploads are VERIFIED off-site | e-mail + "fail" signal |
| The health check itself never runs, cron stops, **the whole hosting account or its mail is down** | **External monitor** (Healthchecks.io): expects the daily success ping from the off-site and health jobs; if a ping does not arrive within its period + grace time, *its own* servers e-mail you | Healthchecks.io e-mail — independent of Hostinger |
| Website down (optional) | An external uptime monitor (e.g. UptimeRobot) checking `https://sadms.shop` | its own e-mail/app |
| Silence mistaken for health | Monday digest e-mail; restore marker older than 40 days raises a problem | e-mail |

**Service cost:** Healthchecks.io and UptimeRobot both offer free plans sufficient for this (a handful of checks,
e-mail alerts) according to their published plans at the time of writing — confirm on their pricing pages when
signing up; no paid plan is needed or bought. Google Drive: free up to the account's 15 GB (§3).
**Proof required after installation:** one deliberately failing run and one deliberately missed ping must each
reach every recipient before alerts count as working.

## 6. Restore tests — where and how

* **Where:** on a workstation with Docker (this Mac, or any computer you control), **never on the hosting account**.
  Monthly; the health check alerts if the last success is older than 40 days.
* **How** (`workstation/restore_test.sh`): download the newest off-site set → decrypt → verify every checksum and the
  delivery-proof file count → restore the database into a throw-away MariaDB 11.8 container started with
  **`--network none`** (no internet, no route to production, no mail) → the table count must equal the tables defined
  in the dump; key row counts reported → download the photo mirror and require an **identical file list and sizes**
  to the last server-verified state → delete the container and working folder.
* **Never** restores over the live database. **No application code is run** on restored data, so no SMS, e-mail or
  other notification can be triggered from it. The downloaded files contain customer data: keep the workstation disk
  encrypted (FileVault); the working folder is deleted afterwards.
* A pass writes `control/restore_ok.txt` to the Drive (date, set name, counts — no customer data).

## 7. Authentication and encryption-key recovery (no secrets in chat, ever)

* **Google access:** during setup *you* sign in to Google in your own browser (rclone's `authorize` step on your
  computer) and paste the resulting token into the server's setup prompt **in your own SSH session** — never into this
  conversation. Scope `drive.file`: rclone can see **only the files it creates**, not the rest of the Drive.
  Revoke at any time: Google Account → Security → third-party access → remove rclone.
* **Encryption passwords (two):** you choose or generate them during setup and store them in **two places**: your
  password manager and a sealed paper copy kept separately. The server keeps them in `rclone.conf` (chmod 600;
  rclone "obscures", it does not encrypt) — anyone with full control of the hosting account could read them, but such
  a person could already read the live database; the encryption protects the copies held at Google.
* **Recovery is tested every month:** the workstation's remote is configured from **your recorded passwords**, not
  copied from the server, so each passing restore test proves the recorded key works. A wrong or lost password makes
  the copies unreadable by anyone (tested: wrong key → FAIL). To rotate, create a new remote with new passwords;
  older copies stay readable only with the old ones.
* **Monitor ping URLs** and alert addresses are written only into `~/sadms-backup/etc/backup.conf` on the server.
* My own access stays the existing key-based SSH; no new credential is created for me.

## 8. Retention and deletion safety

* Deletes **only** (a) verified daily sets inside `~/backups/pod_automated/` and (b) the remote's own `daily/` and
  `uploads/versions/` folders. **Never** `~/sadms_release_backups`, other `~/backups/*` folders, `domains/*/backups`,
  `public_html.bak_*`, the live uploads, or the remote's `uploads/current` / `control`.
* A local set is deleted only if: older than 14 days · not among the newest 14 verified sets · passes local
  checksums · recorded VERIFIED off-site with the **same file list** · and its off-site copy **re-verifies right then**.
  Symlinks and paths outside the backup folder are refused. Remote deletions go to the Drive trash (~30 days).
* **Deletion is DISABLED** until the file `~/sadms-backup/etc/PRUNE_ENABLED` exists — to be created only after the
  first off-site set has been downloaded, decrypted and successfully restored (the restore test prints the line).
* Proposed numbers (your decision): server 14 days · off-site 35 daily + first-of-month for 12 months · replaced/deleted
  photos 365 days.

## 9. Local test evidence (synthetic data only — no production data used)

* Server scripts, PHP 8.2 Linux container, stand-ins for Drive/mail/monitor: **40/40**. Includes backfill of 51 sets,
  nothing readable on the "Drive", start/success/fail pings, jobs that never started, corrupted set refused, mass
  deletion stopped before any change, only the changed photo versioned, Drive-full refusal, deletion disabled by default,
  dry run, verified-only deletion, tampered remote copy keeps its local set and alerts, symlink/release backups
  untouched, 35-day + monthly remote retention, 365-day versions, hung job timed out and reported.
* Workstation restore test, macOS + Docker: **7/7**, three consecutive identical runs. Includes full restore pass,
  network-less container, clean-up, **wrong recorded key → FAIL**, **tampered off-site file → FAIL**, failed run does
  not overwrite the pass marker.
* Two defects found and fixed by these tests: rclone's own `--max-delete` stopped only part-way (replaced by a
  pre-check that changes nothing); the database readiness check could hit MariaDB's temporary init server (now waits
  for the real server and requires table count = tables in the dump).

## 10. What I need from you

See the four questions at the end of `P15_backup_setup/SETUP_CHECKLIST.md`.
