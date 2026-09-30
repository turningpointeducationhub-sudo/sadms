# SADMS — CURRENT SOURCE HANDOVER CANDIDATE (sanitised) — 2026-09-30

This archive is the **current source handover candidate**. It is the reviewed, sanitised Git-ready copy (exactly the
files staged in the prepared repository), intended for sharing with the client and the incoming developer.

**Baseline.** Backend = production after P18 (all 83 PHP files identical to production, checked 2026-09-29/30).
Frontend = live source **plus one undeployed change**: the sign-in placeholder in `apps/web/src/pages/LoginPage.tsx`
reads "Enter your email or mobile number" (not yet on the live site). The frontend source is therefore **not identical
to production** until that change is deployed.

`ARCHIVE_MANIFEST.sha256` (inside) lists every file with its SHA-256.

## Included
Frontend and backend source, tests, `package.json` / `package-lock.json`, `composer.json` / `composer.lock`,
`apps/api-php/vendor/` (hand-vendored mPDF + PhpSpreadsheet; see `REPOSITORY_NOTES.md`), migrations and rollbacks,
scheduled-job and backup scripts, `.env.example` files (variable names only), repository docs, the handover package
(`HANDOVER/`, incl. combined PDFs and verification evidence), release records (`.release-audit/`: deployment log,
manifests, patches, P15 backup tooling, **P18 deployed**, **P19 proposal only**), the retired Node app (history).

## Excluded — not recoverable from this archive
* **Configuration and secrets:** all `.env` files, database credentials, JWT secret, backup/rclone configuration and
  encryption passwords, Google/Healthchecks credentials, hosting and SSH access.
* **Business data:** the database and all dumps/backups, customer and staff records, payments, invoices; restricted
  reconciliation reports; two internal documents naming retailers and balances.
* **Uploads and files:** product/shop images, attendance selfies, proof-of-delivery photos and signatures; server logs.
* **Rebuildable items:** `node_modules/`, built `apps/web/dist/`, mPDF font cache.

## Personal data
Real personal data found in test and legacy files (a staff name/e-mail; phone numbers of an active executive, the
Super Admin and deleted records, incl. +91 and 9-digit variants) is replaced with synthetic values. The exact contents
were re-scanned on 2026-09-30 (text, PDFs, spreadsheets; all separator/prefix formats): **0 occurrences**.
Earlier recovery archives (`…_r1`–`r3`, P18 archives, git-prep snapshots) are **private** and are **not** sanitised
sharing copies.
