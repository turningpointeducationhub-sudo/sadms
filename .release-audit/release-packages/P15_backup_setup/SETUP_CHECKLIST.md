# P15 backup setup — short checklist

Nothing below has been done on production. Steps marked **(you)** involve secrets or accounts and happen in your own
browser / SSH session — never paste passwords, tokens or ping URLs into the chat.

## Before installation
1. **(you)** Answer the four questions at the bottom.
2. **(you)** Create a free Healthchecks.io account with the alert address; create two checks — "sadms-offsite" and
   "sadms-health" — period 1 day, grace 2 hours. Keep their ping URLs for step 6.

## Installation (after your approval)
3. **(me)** Upload `files/` to the server and run `install_on_server.sh` → `~/sadms-backup/` with scripts and the
   checksum-verified rclone. No schedule, no secrets, pruning disabled.
4. **(you, with your developer's hands-on help)** Create your own Google sign-in client in Google Cloud (Desktop app,
   scope `drive.file`, published "In production"); save Client ID + secret in your password manager.
   **(you)** Run `bash ~/sadms-tools/connect_backup_drive.sh` in an ordinary Mac Terminal: paste the client (hidden),
   approve in the browser, paste two passwords you created in your password manager (hidden). It writes and tests the connection.
5. **(me)** Dry checks: `rclone about sadms-crypt:` shows free space ≥ the §3 need; a one-file encrypted round trip.
6. **(you)** Edit `~/sadms-backup/etc/backup.conf`: `ALERT_TO`, `ALERT_FROM`, `HC_OFFSITE_URL`, `HC_HEALTH_URL`
   (and any retention numbers you changed). Never reuse one ping URL for two jobs.
7. **(me)** First run by hand: `~/sadms-backup/bin/run_job.sh offsite HC_OFFSITE_URL ~/sadms-backup/bin/offsite_sync.sh`
   (backfills existing sets, 40 per run; first photo upload ≈ 330 MB), then `backup_health.sh`.
8. **(you, in hPanel → Advanced → Cron Jobs; the existing 21:30 and 18:45 jobs stay untouched)** add — AFTER the alert
   tests pass — these three (server time is UTC; full paths because cron has no login shell):
   ```
   15 22 * * *  /home/u339720665/sadms-backup/bin/run_job.sh offsite HC_OFFSITE_URL /home/u339720665/sadms-backup/bin/offsite_sync.sh
   30 23 * * *  /home/u339720665/sadms-backup/bin/run_job.sh health HC_HEALTH_URL /home/u339720665/sadms-backup/bin/backup_health.sh
   45 23 * * 0  /home/u339720665/sadms-backup/bin/backup_health.sh --digest
   ```
   The digest runs Sunday 23:45 UTC (after that day's 21:30 / 22:15 / 23:30 jobs). The originally planned Monday 07:00
   would always have reported "no backup today". The prune line (`45 22 * * * … prune_backups.sh --apply`) is NOT
   added until cleanup is approved separately. `crontab` does not exist on this host: schedules are visible only in
   hPanel (each job that runs gets a ~/.logs/cronjob_* file).

## Proof (before anything counts as working)
9. **Alert test (you confirm receipt, incl. spam folder):** one deliberately failing run → e-mail + Healthchecks
   "down"; one skipped health run → Healthchecks alert on its own.
10. **(you + me, workstation)** Install rclone + Docker Desktop on your computer; configure `gdrive` (your browser
    sign-in) and `sadms-crypt` **by typing the passwords from your password manager** (not by copying the server
    file). Run `workstation/restore_test.sh`. Must end `RESULT: PASS` with uploads checked.
11. **Only then** create `~/sadms-backup/etc/PRUNE_ENABLED` with the line the restore test prints. Until then nothing
    is ever deleted.
12. Monthly: repeat step 10's restore test (the health check reminds you after 40 days).

## The four questions for you

1. **Account choice:** which Google account should hold the encrypted copies — a business-owned account
   (recommended) or your existing one? Is Healthchecks.io (free plan) acceptable as the independent monitor, and do
   you also want a free website uptime monitor? (Only the choice — no password.)
2. **Alert recipients:** one or two e-mail addresses to receive failure alerts and the weekly digest.
3. **Retention:** accept server 14 days · off-site 35 daily + 12 monthly · replaced/deleted photos 365 days — or give
   your numbers.
4. **Scheduling access:** will you add the four hPanel cron lines yourself (≈5 minutes, exact lines above), or give me
   hPanel access to add them?
