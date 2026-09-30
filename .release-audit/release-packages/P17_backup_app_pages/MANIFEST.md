# P17 — SADMS Backup public pages (for Google app publishing) + monitoring privacy correction

**Status: DEPLOYED 2026-09-28T09:00:24Z** (server UTC), verified — see `DEPLOYMENT_LOG.md` "P17". Operator: Turning Point Infotech Pvt. Ltd.; contact turningpointeducationhub@gmail.com; dated 28 September 2026.
Backup scheduling stays off; deletion stays disabled.

## Why
Google Cloud → Google Auth Platform: **Publish app** is disabled until the Branding page is complete. For an External
app with the `drive.file` scope it needs an app home page, a privacy-policy link (terms optional) on an **authorized
domain**, and that domain must be **verified in Google Search Console**. Without publishing, an External app stays in
"Testing", and Google expires its sign-in after 7 days — the nightly backups would stop weekly.

## Existing pages checked (read-only, 2026-09-28)
`https://sadms.shop/privacy`, `/privacy-policy`, `/terms`, `/privacy.html` all return the SADMS app's login shell
("SFA · Distribution Management"), not a page — **no suitable pages exist**. The server's `.htaccess` serves real
files and folders directly (`!-f`/`!-d` rules), so a static folder works **without changing `.htaccess`, the app or
its build**.

## Pages (static HTML, no scripts, no tracking, no external resources)
| Published URL (after approval) | File | Purpose on the Branding page |
|---|---|---|
| `https://sadms.shop/backup-app/` | `files/public_html/backup-app/index.html` | App home page |
| `https://sadms.shop/backup-app/privacy.html` | `…/privacy.html` | Privacy policy link |
| `https://sadms.shop/backup-app/terms.html` | `…/terms.html` | Terms of service link (optional) |

Content follows the actual P15 implementation: `drive.file` only (sees only its own files); what is uploaded; client-side
encryption (rclone crypt: XSalsa20-Poly1305 contents, AES-256 EME names, keys from two operator passwords); token
stored only on the operator's hosting account; restore tests isolated; retention (35 daily + 12 monthly, photo
versions 365 days, server 14 days, deletion only after a successful restore, Drive trash ~30 days); revocation path;
Google API Services User Data Policy / Limited Use statement; monitoring receives signals only.

**Placeholders you must supply (nothing invented):** `[OPERATOR NAME]` (the business name to show publicly),
`[CONTACT EMAIL]` (public contact for privacy requests; should match the consent screen's support email),
`[DATE OF PUBLICATION]` (filled on the day of publishing).

## Monitoring privacy correction (P15 tooling, found while writing the policy)
The installed `run_job.sh` sent the last lines of each job log to Healthchecks.io; those include the Drive's free
space (data obtained from Google), which Google's Limited Use rules restrict from third parties. Corrected locally:
pings now carry only the signal (fail pings: "job <name> failed (<reason>)"); details go only to the operator's own
alert e-mail. Server tests **47/47** incl. new S12 (no ping body contains log text, free space or file names).

| File | installed now (sha256) | corrected (sha256) |
|---|---|---|
| `~/sadms-backup/bin/run_job.sh` | `b88beae4fcae269bcb8e883c8f4fa7b1e7201416b7f018bfc63c89cc458e3340` | `fe925608b8ad9d36639e1ac4b30a9f1f6aa74a7f0072ee0341045470202306d4` |
| `~/sadms-backup/bin/common.sh` | `0de77e1275d2a91c7901d75ee72f2a93eb1ecfa4a7fd2489777085db84a15437` | `03e74cdce6c3d28455ffc9cef7a3b8e9b6986c51dc5f878a0b05d2659298dbb9` |

No ping has ever been sent (no monitor URL is configured yet), so nothing was disclosed.

## Google domain-ownership verification (you, signed in as the business account)
Authorized domain: **`sadms.shop`**. Verify it in **Google Search Console** (search.google.com/search-console) →
Add property → **Domain** → `sadms.shop` → Google shows a **TXT record** (`google-site-verification=…`).
Add it in **hPanel → Domains → sadms.shop → DNS / DNS records** (the domain's nameservers are Hostinger's
`dns-parking.com`), type TXT, name `@`, value exactly as shown; then press Verify (DNS can take minutes to hours).
Use the same Google account that owns the Cloud project. The TXT record changes no website or e-mail behaviour.
(Alternative: a URL-prefix property verified by uploading Google's HTML file to `public_html` — a production file change
needing approval; the DNS route is preferred.)

Then Branding: Home page `https://sadms.shop/backup-app/`, Privacy policy `…/privacy.html`, Terms `…/terms.html`,
Authorized domains `sadms.shop`; leave the **logo empty** (a logo triggers Google's brand review); Save → Audience →
**Publish app**. With only `drive.file`, Google should not require an app review; if it asks for verification, stop and
tell me.

## Publishing steps (after approval — not done)
1. Fill the three placeholders; re-validate (no placeholders left).
2. Backup: note that `public_html/backup-app` does not exist (nothing to overwrite).
3. Upload the folder to `public_html/backup-app/` (files 644, folder 755), staged then renamed into place.
4. Verify `https://sadms.shop/backup-app/`, `…/privacy.html`, `…/terms.html` return **200** with the SADMS Backup
   titles (not the app shell); the app at `/` still 200; `.htaccess` and `index.html` hashes unchanged.
5. Replace the two P15 scripts with the corrected ones (hash-checked, atomic rename); nothing scheduled.
**Rollback:** delete the `backup-app` folder; restore the two scripts from the backup.
