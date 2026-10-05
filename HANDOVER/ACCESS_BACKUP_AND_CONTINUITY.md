# SADMS — Access, Backup and Continuity Guide

**Version:** 1.1 · **Status date:** 2026-09-29 (backup records re-checked 11:43 UTC) · **Audience:** the business owner and the incoming developer

[← Handover index](README_HANDOVER.md) · [Technical guide](TECHNICAL_ARCHITECTURE_AND_MAINTENANCE.md) · [Requirements and status](REQUIREMENTS_AND_DELIVERY_STATUS.md) · [Evidence](EVIDENCE_REGISTER.md)

> **This document contains no passwords, tokens, keys or connection strings — and none may be added to it.** Credentials move only through the process in §5.

---

## 1. Summary

| Question | Answer (2026-09-29, re-checked 11:43 UTC) |
|---|---|
| Is the database backed up every day? | **Yes, on the same server** — 21:30 UTC (03:00 IST), last success 2026-09-28 (E01-h) |
| Are photos (uploads) backed up? | **Only in the off-site copy**, which has run manually, not on a schedule |
| Is there a copy outside Hostinger? | **Yes, encrypted in Google Drive**, last verified 2026-09-29 08:41 UTC — but **not automatic yet** |
| Has a restore been tested? | **Yes, once**: 2026-09-29 on the owner's Mac, from the off-site copy — database (60 tables, row counts matched) and 1,030 photos (content checksums matched) **PASS** (E32) |
| Will anyone be told if a backup fails? | **Partly.** Healthchecks.io ping addresses configured 11:36 UTC. **Test A passed** 11:37 UTC: a deliberately failing job produced both the Healthchecks "down" e-mail and the server's failure e-mail, and the owner confirmed both arrived; the recovery ("up") e-mail also arrived at 11:43 UTC (E50). **Test B** (alert when a job does not run at all) is **pending**. The real backup jobs that would send these signals are **not scheduled yet** |
| Is the source code backed up? | **Partly.** A verified private recovery archive now exists **on the developer's computer only** (§7). It is not yet in a client-owned location or Git repository |
| Is the server configuration (`.env`) backed up? | **Not evidenced** |

---

## 2. What must be protected

| Asset | Where | Size (2026-09-29) | Why it matters |
|---|---|---|---|
| Database (all business records) | Hostinger MariaDB | dump ≈ 2.9 MB compressed, growing ~0.1 MB/day | Orders, invoices, retailers, payments, users |
| Delivery proofs (photos/signatures) | `storage/pod_evidence/` | 604 KB | Proof of delivery; meaningless without the database |
| Uploads (product/shop photos, selfies) | `public_html/uploads/` | 325 MB | Grew about 287 MB in September (E32) |
| Runtime configuration | `.env` | small | Needed to reconnect the app to its database |
| Source code | Developer's computer | — | Needed for any change or rebuild |
| Backup encryption passwords (2) | Owner's password manager | — | Without them the off-site copies **cannot be read by anyone** |
| Google sign-in client (OAuth) and Drive account | Owner's Google account | — | Needed for off-site copies to keep working |

---

## 3. Backups: what exists and its status

### 3.1 Status matrix

| Backup | Configured | Last run completed | Contents verified | Recovery tested |
|---|---|---|---|---|
| **Daily on-server set** — full database dump + delivery-proof archive + checksum manifest (`backup_pod.sh`, hPanel cron 21:30 UTC) | **Yes** (E01-h) | **Yes** — 2026-09-28 21:30 UTC "completed successfully" | **Yes, per run** — the script checks gzip/tar integrity and file counts and records SHA-256 (E31) | Rehearsed with `restore_drill.sh` on 2026-09-21 (E37); per-release dumps restore-verified (E34) |
| **Off-site encrypted copy** — daily sets + incremental photo mirror with old versions, to Google Drive via rclone crypt | **Connected** (connection file present, E01-i). **Not scheduled** (no hPanel job, E01-h) | **Yes, manually** — ledger VERIFIED rows up to 2026-09-29 08:41 UTC (daily set 2026-09-28; 1,041 photos) | **Yes** — each upload re-verified; photo SHA-256 manifest | **Yes — PASS 2026-09-29** (set 2026-09-27; DB 60 tables; 1,030/1,030 photos; older-version recovery test PASS) (E32) |
| **Health check + weekly digest** | Tooling installed; health ping address set 11:36 UTC | **Not scheduled** (still only 2 hPanel jobs at 11:43 UTC) | — | — |
| **Failure alerts** (Healthchecks.io primary; e-mail best-effort) | **Configured 2026-09-29 11:36 UTC**: off-site and health ping addresses set; alert and sender addresses set | Test job `alerttest` 11:37 UTC (fail) and 11:43 UTC (success) | **Test A PASSED** — owner confirmed the Healthchecks "down" and "up" e-mails and the server failure e-mail in the inbox (E50) | **Test B (missed run) pending** |
| **Retention / deletion of old copies** | Values configured (server 14 days · off-site 35 daily + 12 monthly · photo versions 365 days); deletion **disabled** (`PRUNE_ENABLED` absent; no prune job; no prune ping address) | — | — | — |
| **Per-release backups** (`~/sadms_release_backups/pre_*`) | Taken before each release P2–P17 | Yes | Dumps restore-verified at each release (E34) | Rollback kits recorded, not exercised on production |
| Source code | Private recovery archive created 2026-09-29 (§7) | Yes (manual, once) | **Yes** — archive checksum, 2,243-file manifest, extraction test, file-by-file comparison with the working tree | Not a restore of the application; build from the archive not yet tested |
| `.env` configuration | **Not evidenced** | — | — | — |

**Encryption:** off-site file contents are encrypted with XSalsa20-Poly1305 and file names with AES-256 EME (rclone crypt) using the two owner-held passwords. Google sees only encrypted data. Google access uses scope `drive.file`, which lets the tool see only files it created (E32, E33).

**Retention (agreed values, not yet active):** server 14 days · off-site 35 daily + 12 monthly · replaced/deleted photos 365 days (E39). Until deletion is enabled, nothing is deleted and daily sets accumulate on the server.

### 3.2 How to check the last successful backup

*Client (no technical access):* ask the developer, or — once Healthchecks.io is set up — open the Healthchecks dashboard: both checks should be green.

*Developer (read-only, via SSH):*

```bash
ls ~/backups/pod_automated | tail -3                      # newest daily set dates
grep status= ~/backups/pod_automated/$(ls ~/backups/pod_automated | tail -1)/manifest_*.txt
ls -la ~/.logs/ | grep cronjob                            # each scheduled job's last run time
tail -3 ~/sadms-backup/state/offsite_ledger.tsv           # last VERIFIED off-site rows
```

(Commands verified in this inspection; they only read.)

### 3.3 Recovery procedures (do **not** run during normal operation)

The detailed, tested procedures are in `docs/OPERATIONS.md` (Restore), `apps/api-php/docs/POD_BACKUP_RECOVERY.md`, and the P15 workstation script `restore_test.sh` (E31, E32, E37). Principles:

1. **Never restore an old dump over the live database.** Restore into a separate scratch database first.
2. **One lost photo / proof:** extract that file from the newest archive or the off-site mirror.
3. **Some rows lost or damaged:** restore to scratch, extract the rows, compare with live data, re-insert with a reviewed statement.
4. **Total loss of the server:** create a new hosting space and database → restore the latest verified dump → restore `storage/pod_evidence` and `uploads` → recreate `.env` (new database credentials, **new** `JWT_SECRET`; everyone signs in again) → deploy backend `src/`, `vendor/`, `bin/`, `public_html/index.php`, `.htaccess` and the frontend build from the source archive → point DNS → re-add the hPanel cron jobs → verify (technical guide §13.5). Everything after the backup time is lost and must be re-entered from paper records.

**Prerequisites for any recovery:** the source archive; hosting (or replacement) access; the two backup encryption passwords; access to the Google account holding the copies; a computer with rclone and Docker (for the workstation test); a developer.

### 3.4 Remaining steps to make backups complete (P15)

| Step | Who | Status |
|---|---|---|
| Create Healthchecks.io account + two checks ("sadms-offsite", "sadms-health"); save their URLs on the server with `configure_healthchecks.sh` | Owner (+ developer) | **Done on the server 2026-09-29 11:36 UTC** (URLs present; values not read). Owner to confirm the account and checks exist |
| Add three hPanel cron lines (off-site 22:15, health 23:30, digest Sunday 23:45 UTC) — exact lines in the P15 `SETUP_CHECKLIST.md` step 8 | Owner in hPanel | **Pending** |
| Alert test A (a deliberately failing off-site run) and B (a missed health ping) | Developer + owner confirms receipt | **A passed 2026-09-29 11:37–11:43 UTC (owner-confirmed receipt); B pending** |
| Review a retention dry run, then enable deletion | Owner approval | **Pending (deliberately deferred)** |
| Monthly restore test on a workstation | Owner + developer | First one passed 2026-09-29; next due by ~2026-10-29 |
| Keep the Google OAuth app "In production" (a "Testing" app's tokens expire after 7 days) | Owner | Verify in Google Cloud console |

---

## 4. Ownership, accounts and renewals register

Facts are recorded only where evidenced. "Unknown" means the owner must confirm. No costs, dates or contract terms have been invented.

| Asset / account | Purpose | Current owner if known | Client ownership / access status | Renewal date if known | Transfer action | Verification needed |
|---|---|---|---|---|---|---|
| **Domain `sadms.shop`** | Website address | Unknown (registrar not confirmed; DNS is on Hostinger nameservers) | Unknown | Unknown | Confirm registrar and registrant; if held in the developer's account, transfer to a client-owned account | Owner to check registrar account; WHOIS/registrar dashboard |
| **DNS** | Points the domain to the server; Google verification TXT record | Hostinger (`dns-parking.com` nameservers) under the hosting account | Same as hosting | — | Moves with the hosting/domain account | Confirm who can edit DNS in hPanel |
| **Hostinger hosting account** (shared with 7 other websites) | Runs the site, database, cron jobs | Unknown whether client or developer is the account holder | Unknown | Unknown | Client should hold the account or be the owner of a separate account for SADMS; change password; enable 2-factor authentication | Owner confirms account holder, plan and renewal in hPanel. **Note:** 7 other sites share the account (E33) — decide whether SADMS should move to its own plan |
| **SSL certificate** | HTTPS | Let's Encrypt via Hostinger | Automatic within hosting | Current certificate valid until **2026-10-31** (E01-b) | None if auto-renewal is on | Confirm auto-renewal in hPanel before mid-October |
| **SSH access to the server** | Developer maintenance | Developer's key-based access | Client should control who has keys | — | Remove the outgoing developer's SSH key at the end of tenure; issue new access to the incoming developer | Owner reviews SSH keys in hPanel |
| **Database administration** | Direct DB access (phpMyAdmin in hPanel) | Via hosting account | Via hosting account | — | Change the database password after handover (update `.env` at the same time — developer task) | Developer + owner |
| **Application Super Admin login** | Full control of SADMS | Client (1 active Super Admin) | Unknown who knows the password | — | Owner changes it; store in password manager; consider a second admin | Owner |
| **Source code** | Maintenance and rebuilds | Turning Point Infotech Pvt. Ltd. (developer's computer) | **Client has no copy.** A verified private archive exists on the developer's computer (§7) | — | Hand the archive to the client through a private channel; create a client-owned private Git repository and push the prepared copy | Owner confirms they can download it; incoming developer confirms it builds (`npm run build`) |
| **Google account holding backup copies** | Off-site backups | A business Google account chosen by the owner (E39) | Client | — | None (already owner-held); ensure more than one person can access it | Owner confirms recovery options on that account |
| **Google Cloud OAuth client (Desktop app, `drive.file`)** | Lets the backup tool reach Drive | Owner (created 2026-09-28) | Client | — | None; keep client ID/secret in the password manager | Confirm "In production" status |
| **Google Search Console (sadms.shop verified)** | Required for the OAuth app branding | Owner | Client | — | None | Confirm owner access |
| **Backup encryption passwords (2)** | Decrypt off-site copies | Owner's password manager (E32) | Client | — | None; add a sealed paper copy stored separately (recommended in E33) | Owner confirms both are stored in two places |
| **Healthchecks.io** | Backup failure alerts | Not yet created | — | — | Owner creates with a business e-mail | Pending |
| **Public backup-app pages** (`/backup-app/`) | Google's branding requirement; names the operator as Turning Point Infotech Pvt. Ltd. | Deployed by the developer (P17) | On client's site | — | Update the operator/contact details if the operator changes after handover | Owner decides |
| **Business e-mail for alerts** | Receives backup alerts | Set on the server (address not reproduced here) | Unknown who reads it | — | Point alerts to an address the client monitors | Owner |
| **Developer workstation tools** (`~/sadms-tools`, rclone on the owner's Mac) | Guided backup connection and restore test | Owner's Mac | Client | — | Keep; document which computer | Owner |

**External services not used by SADMS:** SMS gateway, e-mail sending service, payment gateway, Google Maps API key, accounting software, app stores.

---

## 5. Secure credential transfer process

1. **List** every credential needed (hosting, domain registrar, SSH, database, Super Admin, Google account, OAuth client, two encryption passwords, Healthchecks) — names only, no values — using §4.
2. **Transfer in person or through a password manager's sharing feature** (for example a shared vault). Never by e-mail, chat, SMS or inside this documentation.
3. **The client changes** every password the developer knew, immediately after receiving it: hosting, registrar, database (with `.env` updated by a developer at the same time), Super Admin.
4. **Rotate the JWT signing secret** after the developer's access ends (developer task; all users sign in again once).
5. **Remove** the outgoing developer's SSH keys and any hosting sub-user.
6. **Do not change** the two backup encryption passwords casually: older copies stay readable only with the old ones. If rotating, create a new encrypted remote and keep the old passwords until old copies expire.
7. **Record** in the acceptance form ([TRAINING_AND_ACCEPTANCE_CHECKLIST.md](TRAINING_AND_ACCEPTANCE_CHECKLIST.md#part-f--handover-acceptance-record-blank-template), Part F) which credentials were handed over and changed — without writing the values.

---

## 6. Continuity scenarios

| If this becomes unavailable… | Effect | What to do |
|---|---|---|
| The developer (after tenure ends) | No code changes or technical support | Incoming developer uses this package + source archive; client holds all accounts |
| The developer's computer | **Frontend source lost** unless the archive/Git repository exists | Complete outstanding item 1 before tenure ends |
| Hostinger account (non-payment, suspension, account holder unreachable) | Site and database offline; on-server backups lost | Restore from the Google Drive copy to new hosting (§3.3) — needs source, passwords, a developer |
| Domain lapses | Site unreachable by name | Renew at the registrar; keep auto-renew on |
| Google account / OAuth client | Off-site copies stop; existing copies unreachable | Keep account recovery options current; re-authorise with the guided script |
| Backup encryption passwords lost | **All off-site copies unreadable** | Prevent: two stored copies. If lost, create a new remote with new passwords immediately |
| Shared hosting disk full (8 sites) | Uploads and backups fail | Monitor hPanel resource usage monthly; enable retention |

---

## 7. Source code preservation (2026-09-29)

| Item | Status |
|---|---|
| Archive | `~/SADMS_Recovery/2026-09-29/sadms-source_2026-09-29_r3.tar.gz` on the **developer's computer** (folder permissions owner-only). Earlier revisions r1 and r2 (same source; older handover documents) are kept alongside |
| Checksum | SHA-256 in the `.sha256` file next to each archive; verified with `shasum -a 256 -c` |
| Contents check | `ARCHIVE_MANIFEST.sha256` inside the archive lists every file (2,243+); extraction test: every file matches; every source file identical to the working tree except the 4 sanitised test files (OBS-11) and 2 added files (`ARCHIVE_README.md`, `apps/api-php/.env.example` with variable names only) |
| Included | Frontend and backend source, tests, lockfiles, migrations, rollbacks, scripts, scheduled-job scripts, vendored PHP libraries (mPDF cannot be re-downloaded exactly), docs, this handover package, release records and the complete off-site backup tooling |
| Excluded — cannot be recovered from the archive | `.env` files and all credentials; database contents and dumps; uploads, selfies and delivery proofs; logs; `node_modules`; built `dist/`; two internal documents naming retailers and balances; evidence folders and sample files derived from production data |
| Git | Prepared at `~/SADMS_Recovery/2026-09-29/git-prep/sadms`: `git init` on branch `main`, new `.gitignore`, files **staged, not committed, no remote**. Credential scan of the staged files: no private keys, cloud tokens, OAuth tokens or production secrets; **no live production database password or JWT secret** (checked by comparing SHA-256 fingerprints with the server values, never the values themselves). Remaining credential-like strings are local-only: synthetic test secrets in test and rehearsal scripts, example values in the retired Node app, a local development database password in `docker-compose.yml`, and synthetic monitor URLs in a backup-tool test |
| Update 2026-09-30 | Git-ready copy re-synced to the **deployed P18 baseline** (83/83 backend files = production), P18 package, P19 proposal (labelled), current handover docs; personal data replaced with synthetic values (OBS-11); **2,260 files staged, 0 commits, no remote**. Previous copy preserved as `git-prep_pre_p18sync_20260929T185722Z.tar.gz`. Note: the r3 archive still holds some real phone numbers in test/legacy files — keep it private |
| Update 2026-09-30 (b) | **Undeployed frontend change (2026-09-30):** `apps/web/src/pages/LoginPage.tsx` sign-in placeholder changed to "Enter your email or mobile number" (1 line; removes a phone number that matched a production record; no behaviour, validation or authentication change). Tests 23/23, `tsc` clean, production build OK (candidate index `6d6a9cd2…`). **Not deployed:** the live frontend (`b84fd560…`) still shows the old placeholder, so the frontend source is **not** identical to production. New sanitised source archive `sadms-source_SANITIZED_2026-09-30_handover-candidate.tar.gz` = **current source handover candidate**. **r3 and earlier archives contain known personal data (real phone numbers in test/legacy files) — private recovery use only, never the sharing copy** |
| Upload 2026-09-30 | Sanitised candidate pushed to **private** GitHub repository `turningpointeducationhub-sudo/sadms`, branch `main`, commit `954dba32af97ca63051c3c345cce5f3fcc4b6439` (single commit; fresh-clone check: 2,261 files, 0 mismatches). **Client ownership, receipt, administrator and acceptance not confirmed** — the owner is a personal GitHub user account supplied by the developer. (This row is in the working tree only; it is not part of the pushed commit.) |
| Missing for push | A **client-owned** private repository (host, organisation/account, repository name, who administers it) and a commit author identity. Nothing has been pushed or published |
