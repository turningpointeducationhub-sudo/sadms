# SADMS backups — handoff (2026-09-30)

> Contains no passwords, tokens or ping URLs. Those live only in your password manager (and sealed paper copy) and in
> the server's `~/sadms-backup/etc/` files (readable only by the hosting account).

## Status

| Area | Status |
|---|---|
| Encrypted off-server copy (Google Drive, rclone crypt) | **Working — verified by manual runs** (2026-09-28/29) |
| Recovery from the off-server copy, without the server | **PASSED** 2026-09-29 on your Mac (restore_20260929T044027Z) |
| Alerts (Healthchecks.io + server e-mail) | **PASSED** 2026-09-29 (test A: failure; test B: missed run) |
| hPanel schedules | **Configured 2026-09-29; first automatic runs happened** 22:15:01Z / 23:30Z (03:45 / 05:00 IST 30 Sep) |
| Scheduled operation | **First scheduled night (29→30 Sep) FULLY VERIFIED** — all 9 checks PASS |
| Cleanup / retention (deletion) | **DISABLED** (no `PRUNE_ENABLED`, no cleanup job) — needs your separate approval |

The 30 September checklist PASSED (all 9 rows). Daily automated backups are running and verified; cleanup/retention stays disabled pending your separate approval.

## Done (with evidence in `evidence/`)

1. **Drive connection** (owner's own Google client, scope `drive.file`; encryption passwords created by you in your
   password manager, never shown) — `connect_tests.txt`.
2. **First off-site run** 2026-09-28 19:33–20:03Z: 18 daily sets (2026-09-10…27) + 1,030 photos, each verified by
   decrypt-compare; 28 Sep set + 11 new photos 2026-09-29 08:26–08:33Z (1,041 photos). Ledger: all VERIFIED, 0 FAILED.
3. **Hostinger fixes** (host has no `/dev/fd`): photo-mirror safety stop now fails closed — installed
   `offsite_sync.sh 4ac64653…`, `prune_backups.sh 7716acac…` — `server_tests.txt` (49/49),
   `hostinger_failclosed.txt` (14/14 on the host).
4. **Recovery check** on your Mac with your recorded passwords: 60/60 tables; row counts identical to the original
   dump; 1,030/1,030 photo checksums; older-photo recovery (replaced + deleted) PASS — `restore_check_2026-09-29.txt`.
5. **Healthchecks** URLs saved privately (`configure_healthchecks.sh`) — `hc_config_tests.txt`.
6. **Alert tests** — `alert_tests_2026-09-29.txt`: A) failure → Healthchecks DOWN + server e-mail in Inbox 17:07 IST,
   UP 17:13 IST; B) missed run → Healthchecks DOWN (arrival time not recorded), UP 17:39 IST.
7. **hPanel schedules configured** by you 2026-09-29 (server/scheduler clock = UTC; existing jobs fire at 21:30 and
   18:45 UTC) — `schedules_2026-09-29.txt`:

   | UTC | IST | Job |
   |---|---|---|
   | 18:45 daily | 00:15 | attendance finalization — **existing, unchanged** |
   | 21:30 daily | 03:00 | database + delivery-proof backup (`backup_pod.sh`) — **existing, unchanged** |
   | 22:15 daily | 03:45 | `run_job.sh offsite …` — off-site copy + verification (new) |
   | 23:30 daily | 05:00 | `run_job.sh health …` — health check (new) |
   | 23:45 Sunday (`7`) | 05:15 Mon | `backup_health.sh --digest` — weekly summary e-mail (new; first 2026-10-04) |

## Checklist — morning of 30 September (after the 03:45 and 05:00 IST runs)

Manual runs do **not** count. Only hPanel writes `~/.logs/cronjob_*` files; every manual run so far was made over
SSH, and the manual heartbeat of the 29th is stamped **08:41Z** — so each item below requires the scheduled times.

**Claude checks on the server (read-only), you check Healthchecks.io:**

| # | Check | Pass only if |
|---|---|---|
| 1 | Nightly backup ran (scheduled) | `~/.logs/cronjob_ixdpQGCBUD` modified **2026-09-29 21:30Z**; set `2026-09-29` exists, `status=SUCCESS` |
| 2 | Attendance job still runs | `~/.logs/cronjob_vaDCB6AQbE` modified **2026-09-29 18:45Z** |
| 3 | Off-site job ran **by the scheduler** | a **new** `~/.logs/cronjob_*` file, modified **22:15–23:45Z on the 29th**, ending `off-site run complete` |
| 4 | Off-site heartbeat is the scheduled one | `heartbeat_offsite` = `2026-09-29T22:xx…Z ok` (not 08:41Z) |
| 5 | Last night's set is off-server and verified | ledger row `daily 2026-09-29 … VERIFIED` stamped **after 22:15Z**; log shows `0 differences found` |
| 6 | Photos mirrored and verified by that run | ledger row `uploads 2026-09-29 … VERIFIED` stamped **after 22:15Z**; content-hash count = photo count |
| 7 | Health check ran **by the scheduler** | another **new** `~/.logs/cronjob_*` file, modified **≈23:30Z**, with `Problems: 0`; `heartbeat_health` = `2026-09-29T23:3x…Z ok` |
| 8 | Monitors checked in (you) | Healthchecks: **sadms-offsite** up, last ping ≈ **03:45–04:15 IST** 30 Sep; **sadms-health** up, last ping ≈ **05:00 IST**; no DOWN e-mail overnight. Pings from 17:07–17:39 IST on the 29th were the manual alert tests — ignore them |
| 9 | Nothing else changed | `PRUNE_ENABLED` absent; hPanel lists exactly 5 jobs; Drive free space ≥ 2 GB |

If rows 3 and 7 find no new `cronjob_*` file although rows 4–7 show 22:xx / 23:3x timestamps, the jobs ran but hPanel
logs them elsewhere: open hPanel → Cron Jobs → **View output** for each new job and confirm the same lines there.
The heartbeat times alone are not enough — the scheduler's own log is the proof.

### Check results

**Attempt 1 — 2026-09-29 18:56Z (00:26 IST 30 Sep): TOO EARLY.** The scheduled runs of that night had not happened
yet (21:30Z / 22:15Z / 23:30Z = 03:00 / 03:45 / 05:00 IST). Nothing from manual runs was counted.

| # | Check | Result | Evidence |
|---|---|---|---|
| 1 | Nightly backup ran (scheduled) | PENDING | set `2026-09-29` not yet created (due 21:30Z) |
| 2 | Attendance job still runs | **PASS** | `cronjob_vaDCB6AQbE` updated 2026-09-29T18:45:01Z, after the hPanel edits |
| 3 | Off-site job ran by the scheduler | PENDING | no new `cronjob_*` file yet (due 22:15Z) |
| 4 | Off-site heartbeat is the scheduled one | PENDING | still the manual 08:41:01Z heartbeat (does not count) |
| 5 | Last night's set off-server + verified | PENDING | no ledger row after 12:00Z |
| 6 | Photos mirrored + verified by that run | PENDING | no ledger row after 12:00Z |
| 7 | Health check ran by the scheduler, `Problems: 0` | PENDING | no `heartbeat_health`; due 23:30Z |
| 8 | Monitors checked in | PENDING | last pings are the manual alert tests of 17:07–17:39 IST |
| 9 | Nothing else changed | **PASS (so far)** | `PRUNE_ENABLED` absent; no job running; owner reports 5 hPanel jobs |

(Attempt 1's time was a fresh server reading when taken; it was superseded by attempt 2.)

**Attempt 2 — 2026-09-30 04:53:44Z = 10:23:44 IST** (Mac 2026-09-30 10:23:43 IST / 04:53:43Z; server
2026-09-30 04:53:44 UTC — clocks agree). Evidence collected read-only before any job was run; no manual run made.

| # | Check | Result | Evidence |
|---|---|---|---|
| 1 | Nightly backup ran (scheduled) | **PASS** | `cronjob_ixdpQGCBUD` modified 2026-09-29T21:30:02Z; set `2026-09-29` (3 files, 21:30:02Z), `status=SUCCESS` |
| 2 | Attendance job still runs | **PASS** | `cronjob_vaDCB6AQbE` 2026-09-29T18:45:01Z |
| 3 | Off-site job ran by the scheduler | **PASS** | NEW hPanel log `~/.logs/cronjob_Zth34MxQaG` 2026-09-29T22:21:08Z, ends `off-site run complete`; lock taken 22:15:01Z; byte-identical to `state/last_offsite.log` |
| 4 | Off-site heartbeat is the scheduled one | **PASS** | `heartbeat_offsite` = `2026-09-29T22:21:08Z ok 367s` (manual one was 08:41Z) |
| 5 | 29 Sep set off-server + verified | **PASS** | ledger `2026-09-29T22:15:20Z daily 2026-09-29 3 files 3,625,255 B VERIFIED`; fresh read-only cryptcheck 04:5xZ: 3 matching, 0 differences |
| 6 | Photos mirrored + verified by that run | **PASS** | ledger `22:21:08Z uploads 1044 files 334,219,567 B VERIFIED`, 1044 content hashes; all 1044 still match the server; Drive copy of the list identical; fresh cryptcheck: 1044 matching. 6 more photos on the server were ADDED 03:20–04:44Z on 30 Sep (after the run) — copied by the next run, not missed. No photo moved to versions. |
| 7 | Health check ran by the scheduler, `Problems: 0` | **PASS** | NEW hPanel log `~/.logs/cronjob_F5IiLAENSg` 2026-09-29T23:30:10Z: `Problems: 0` (set SUCCESS, off-site VERIFIED, uploads VERIFIED, 11,777 MB free, restore 2026-09-29, pruning disabled); `heartbeat_health` `23:30:10Z ok 9s`; identical to `state/last_health.log` |
| 8 | Monitors checked in | **PASS** | owner confirmed in Healthchecks.io: sadms-offsite OK 03:51 IST and sadms-health OK 05:00 IST on 30 Sep (match the server's 22:21:08Z / 23:30:10Z); no DOWN e-mail overnight |
| 9 | Nothing else changed | **PASS** | `PRUNE_ENABLED` absent; no job running; exactly 4 hPanel logs = 2 original + 2 new daily jobs (digest first runs 2026-10-04 23:45Z) |

hPanel **View output** was not needed: the scheduler wrote its own logs for both new jobs.

**Daily automated backups: first scheduled night (29→30 Sep) FULLY VERIFIED — all 9 rows PASS**
(rows 1–7 and 9 from server evidence, row 8 confirmed by the owner 2026-09-30). Cleanup remains DISABLED. Ongoing: first weekly digest 2026-10-04 23:45Z; monthly restore
test by 2026-10-29.

All 9 pass → record "scheduled operation verified (first night)". Any fail → nothing is deleted anyway; tell Claude
the failing row. A DOWN e-mail overnight means a run failed or never started — that is the monitor working.

Also still to see: the first weekly digest e-mail on **Monday 5 October ≈05:15 IST** (it is sent from the sadms.shop
address, which has no mail records — look in spam as well).

## Pending (not done)

1. ~~30 September checklist~~ — **PASSED 2026-09-30**.
2. **First weekly digest** 2026-10-04 23:45Z.
3. **Cleanup / retention** — disabled. When you decide: approve the retention numbers (14 days server · 35 daily +
   12 monthly off-site · 365 days replaced photos), then Claude creates `PRUNE_ENABLED` with the passing restore test's
   line, a third Healthchecks check (`sadms-prune`, separate URL), and gives you the hPanel line — all as a separate,
   approved step. Until then the server's `~/backups/pod_automated` and the Drive grow (≈3.5 MB/day of database sets
   + new photos ≈ 290 MB/month; Drive free 11.5 GiB of 15 GiB).
4. **Server e-mail is best-effort**: sadms.shop has no MX/SPF records; the test e-mail reached the Inbox, but it may
   not always. Healthchecks.io is the primary alert path.

## Your ongoing responsibilities

* **Monthly restore test (you, on your Mac; ~10 minutes)** — start Docker Desktop, then
  `bash ~/sadms-tools/restore_check.sh` and paste from your password manager when asked. It must end
  **"Recovery check PASSED"**. The health check reports a problem if the last pass is older than **40 days**
  (next due by **2026-10-29**; reported as a problem from 2026-11-09). The report lands in `~/sadms-restore-reports/`.
  Never create the `PRUNE_ENABLED` line it prints unless cleanup has been approved.
* **Keep the recovery secrets safe:** the two encryption passwords (password manager + sealed paper, separate from
  the Mac) and the Google sign-in client. Without **both** passwords nobody can read the backups. Never paste them into
  chat, e-mail or documents.
* **Act on alerts:** a Healthchecks DOWN e-mail or a "[SADMS backup] FAILED" e-mail → tell Claude (never paste URLs or
  passwords). A health problem does not delete anything.
* **Keep the Google app published "In production"** (Testing mode would expire access after 7 days) and do not
  remove "SADMS Backup" from the Google account's third-party access.
* **Don't delete or pause** the three new hPanel jobs or the two Healthchecks checks without replacing them.

## If you ever need to recover

The off-server copy is independent of the server: on any computer with Docker, `restore_check.sh` (in `workstation/`)
with your Google sign-in client and the two passwords reaches the backups. Real recovery onto a new server is a
separate, guided task — it is what the monthly test rehearses.
