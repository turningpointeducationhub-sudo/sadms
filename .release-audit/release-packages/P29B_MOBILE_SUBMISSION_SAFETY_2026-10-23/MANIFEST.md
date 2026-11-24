# P29b — Mobile save safety: no duplicate orders/retailers after a lost answer; honest, specific error messages

**Status: PACKAGED, NOT DEPLOYED. Requires the owner's exact approval (§A). Requires the deployed P28d + P29 + P29a (§1).**
Field report 2026-10-23 (Sales Executive Demo Exec, Chrome on Android, phone set to Hindi): SADMS "appears in Hindi, then
changes back to English" (also on opening a new order); "try again" on Add retailer and Create order, also after signing in
again. This package is the urgent submission-safety fix only. Hindi / Marathi screens are a separate package
(`P30_NATIVE_LANGUAGE_SE_WORKFLOW_2026-10-23`). coupgrade.com and the CRM are out of scope.

## 0. Diagnosis (confirmed vs. not confirmed)

Read-only production evidence 2026-10-23 (owner-authorised; READ ONLY transaction; no secrets printed):

* **Confirmed — account is fine:** ACTIVE Sales Executive, no forced password change, 6 beat rows / 2 areas; 2 logins in
  7 days, **0 failed**; one browser at a time (Chrome, "Android 10; K"); no second device, no session take-over.
* **Confirmed — no PHP error logged since 16-Oct** (4xx answers are not logged and there is no access log, so individual
  failed requests cannot be traced; absence of errors is not proof of health).
* **Confirmed — saves happened during the trouble:** 07:57–08:28 UTC ≈22 page reloads (session rotations, no new login),
  and in that window `SO/2026-27/02261` (RTL000001 "hitesh"), `SO/2026-27/02262` (RTL529440, same lines) and retailer
  `RTL742539` "a" were saved.
* **Confirmed in code:** no server-side duplicate protection for orders/retailers (only the button is disabled while a
  request is pending); a server validation error on the retailer's City was never shown at the field (`city` vs
  `address.city`) — the person saw "Please correct the highlighted fields." with nothing highlighted.
* **Confirmed in code:** SADMS has **no interface language system** — nothing reads the phone/browser language, nothing
  sets `<html lang>`; only Ask SADMS (assistant) has its own en/hi/mr. **SADMS cannot show itself in Hindi.** So the
  Hindi Demo Exec sees is produced outside SADMS — browser page translation (Chrome, following the phone's language).
* **Reproduced (Playwright Chromium, Android phone emulation, browser translation MODEL — not his phone, not real Chrome
  translation; `evidence/LANGUAGE_REPRO_MATRIX.txt`):** without translation SADMS stays English on a Hindi/Marathi phone,
  0 crashes, saves once. With translation: crash screen ("Something went wrong … try again") at **Sign in**, after
  **Create retailer** and after **Place Order** — **both records saved (201) before the crash**; a validation error
  (missing City) shown as the crash screen instead of "City is required", form data lost; every new screen appears in
  English first and is translated again a moment later; with one-time ("Translate this page") translation the app is
  **Hindi until a reload/reopen, then English** — the reported pattern. Real Chrome translation could not be automated here
  (its language model never downloads under automation); confirmation on his phone is still needed (§7).

## 1. Required baseline — the deployed P28d + P29 + P29a (and nothing else)

| Item | Required live value |
|---|---|
| `src/` | the 104 PHP files of `backend/EXPECTED_PRODUCTION_SRC.sha256` (verified 104/104 against production 2026-10-23 ~08:24Z) |
| `src/Domain/OrderService.php` | `8973eccf5979d661dad8784b7d33fb3a7182d5ec83e948159781ddab78cad4a7` (replaced) |
| `src/Http/Controllers/OrderController.php` | `3124b28b9b9dff8340757cf51fc508550f0fcf9ef6e93197d4a0d5cfc0ba15ba` (replaced) |
| `src/Http/Controllers/RetailerController.php` | `16f6f73f8474e5c3b6deaf503e8690699693118d772dffdfa57efc9bd45e305c` (replaced) |
| `src/routes.php` | `05dd55a220d8fd9131d2c8bc98a00de50bc014cfdca79be9be86c3c1f9f18b81` — **not changed** |
| `public_html/index.html` | P29a `18aa535341282d0d54fcdbdb92cf43dc3e6666a329dfe78e5fc8c231349b1474` |
| `public_html/index.php` | P25 `52bb17d4…` (not touched) |
| Database | ledger 33 (M14), M15 not yet — or 34 with M15 kept by an earlier rolled-back P29b attempt; loading-gate triggers present |

## 2. Contents (only these change)

| Part | What | sha256 |
|---|---|---|
| M15 `migrations/2026_10_23_submission_keys.sql` | additive: `orders.submission_key` + `retailers.submission_key` (CHAR(36) NULL), UNIQUE `(tenant_id, submission_key)` on each; guarded, re-runnable, refuses without M14; no existing row changes | `d4800232ef1c70392f3d34a48041177ff59dcd2438205730778f7cfe3919e4d6` (rollback `3db1ef2f…`) |
| `src/Domain/OrderService.php` | `create()` gains an optional last parameter (the key, stored only when given); new `findSubmission()` — same company + person + shop + lines → that order; anything else carrying the key → 409 `SUBMISSION_KEY_REUSED` (+44 −4) | `cd5d101947fdab2d32dc4f43cb3a04d7c547112c814f2b65b8f82df1897b4944` |
| `src/Http/Controllers/OrderController.php` | `POST /orders` optional `submissionKey` (uuid); after the existing role/shop checks a repeat answers with the saved order (`replayed: true`, no 2nd audit row); a simultaneous duplicate answers with the winner; key never returned; header `X-SADMS-Submission-Keys: 1` (+28 −5) | `ab0ed36120107db048f128affcec90b7d681b91a7d4b25302d8a2dc7dd94fe4b` |
| `src/Http/Controllers/RetailerController.php` | `POST /retailers` the same (same salesperson + shop name, case/spacing ignored; any duplicate-key race resolved); key validated separately so an edit can never write it; the header also on `GET /retailers` and `/retailers/options`; transaction block re-indented inside `try` (+81 −28) | `c32ba7605ee3cfc298272f5d0a4ad81b85403d0a474bf00acb6d0c8eb86c2c30` |
| Frontend | build **`index.html` f6589dbab14dca19dd9a52bf73e7ccfbabb640946507c5bdd43db2fcc95dc57d**, 83 files, 63 new assets, 0 clashes (`frontend/src_patches/`) | `frontend/UPLOAD_FILES.sha256` |
| `routes.php`, dependencies, settings, existing data | **none** | — |

Frontend: (1) Place Order / Create retailer send a submission key kept per tab against what is submitted — the same
order/shop re-entered after a lost answer, a crash or a reload carries the same key; forgotten once the server confirms
(so a genuinely new identical order later is a new submission), or when the server refuses it (409 — never stuck).
(2) Failure messages by kind: no connection / took too long / server problem → "not certain whether this was saved" and,
**only once this server has confirmed the protection (header)**, "tap again — SADMS shows it instead of saving it twice";
otherwise "check the list before entering it again". Session expired, not permitted, validation, stock → the server's own
words. Entered data stays in the form. (3) A repeat answered by the server: "…was already placed by your earlier tap — it
has not been placed twice." (4) Error screen: no longer "Your data is safe — try again"; says a just-tapped save may already
be saved (check first) and, if the browser is translating, says so. (5) A server error on a nested field (City, Address)
now appears under that field. **Browser translation is NOT blocked** (owner, 2026-10-23: Hindi/Marathi users rely on it
until SADMS has its own Hindi/Marathi — P30).

## 3. Install compatibility (rehearsed)

M15, then OrderService, OrderController, RetailerController, then the frontend. Every intermediate state works: P29a code
with M15 (never names the column); P29b service + P29a controller; P29b backend + P29a page (no key → old behaviour); full
P29b. A P29a page still open on a phone keeps working (no key = old behaviour). After a backend rollback a P29b page no
longer sees the header, so it never claims "safe to tap again".

## 4. Deployment (owner approval §A first; exclusive production access agreed with the P28d and P29 sessions)

```
cd ~/release_staging/P29B_MOBILE_SUBMISSION_SAFETY_2026-10-23
bash tools/1_preflight_readonly.sh                 # PREFLIGHT: ALL PASS — fresh, read-only. FAIL → stop (no backup, no rollback)
BK=$(bash tools/2_backup_before_release.sh)        # verified backup (full DB dump, src, index.html, the 3 files)
bash tools/3_apply_m15.sh "$BK"                     # M15 + ledger row; rows last changed before the start fingerprint-identical
bash tools/4_install_backend.sh                    # 3 files; routes.php unchanged; POST /orders, /retailers + report +
                                                   #   loading-check routes 401 in 5 consecutive rounds (≤ 180 s, else exit 6)
bash tools/5_install_frontend.sh                   # new assets, index.html last
bash tools/6_post_deploy_server_check.sh "$BK"     # SERVER CHECK: ALL PASS — run once, never re-run to obtain a pass
```

Upload: `COPYFILE_DISABLE=1 tar | ssh sadms-hostinger` (umask 077), compare the archive sha256, `sha256sum -c SHA256SUMS`.
Every installed file mode 644 (set by the tools). Step 6 runs the installed code server-side, read-only (methods,
signatures, M15 columns/indexes, a key lookup per company) — it creates no order or retailer. Then `POST_DEPLOY_CHECKLIST.md`.

## 5. Rollback

* **Preflight fails → STOP**: nothing changed; no backup, no rollback.
* **A step fails after changes began →** `bash tools/9_rollback.sh "$BK" --check` (read-only), then `bash tools/9_rollback.sh "$BK"`
  only if the check passes. The guard refuses (exit 7, nothing changed) on a newer release backup, a live `src/` file that
  is neither P29a nor P29b, a missing P29a file, `routes.php` ≠ 05dd55a2, or an `index.html` that is neither P29a's nor
  P29b's. Never force a refused rollback. A partial install is accepted.
* Restores P29a `index.html` first (phones stop sending keys), then RetailerController, OrderController, OrderService;
  requires `src/` = the 104 P29a files; waits for the checked routes to answer 401; moves its backup to
  `~/sadms_release_backups/rolled_back/` (kept) so P29a's own guarded rollback is not blocked. **M15 stays** (harmless to
  P29a code; a retry of P29b accepts it). Optional afterwards: `bash tools/9b_rollback_m15.sh` (refuses while P29b code is
  installed) → schema = P29a exactly, ledger 33.
* Orders/retailers saved while P29b was live stay as they are. **Order once P29b is live: (P30 →) P29b → P29a → P29 → P28d.**

## 6. Verification — `evidence/VERIFICATION.md`

## 7. Owner decisions / open items

1. **Deploy P29b alone now, or together with P30** (Hindi/Marathi screens, separate package and approval). P29b alone stops
   duplicates and false "your data is safe" messages, but while Demo Exec uses browser translation the crash screens remain
   (now saying "may already be saved — check first", and nothing is saved twice).
2. **Today's records** `SO/2026-27/02261` (shop "hitesh", RTL000001) and retailer `RTL742539` "a" — wanted? P29b changes no
   existing record.
3. **Confirmation on Demo Exec's phone** (not possible locally): is Chrome translating SADMS (translate icon / "Translated"
   in the address bar, ⋮ → Translate)? A screenshot of the next error screen (it now says whether the browser is translating).
4. Found, not changed: `RetailerController::generateRetailerCode` is not race-safe — two DIFFERENT shops created at the same
   moment can collide ("That retailer code is already in use."; nothing is saved twice). Separate issue.

## A. Approval wording (the owner copies this exactly to authorise production)

> **I approve deployment of P29B_MOBILE_SUBMISSION_SAFETY_2026-10-23 to sadms.shop on top of the deployed P28d + P29 + P29a state (src/ 104 files with routes.php 05dd55a220d8fd9131d2c8bc98a00de50bc014cfdca79be9be86c3c1f9f18b81, ledger 33, frontend index.html 18aa535341282d0d54fcdbdb92cf43dc3e6666a329dfe78e5fc8c231349b1474), consisting of: migration M15 2026_10_23_submission_keys.sql sha256 d4800232ef1c70392f3d34a48041177ff59dcd2438205730778f7cfe3919e4d6 (two nullable submission_key columns with unique indexes on orders and retailers, no existing row changed); the backend files (sha256, in this order) src/Domain/OrderService.php cd5d101947fdab2d32dc4f43cb3a04d7c547112c814f2b65b8f82df1897b4944 (replacing 8973eccf5979d661dad8784b7d33fb3a7182d5ec83e948159781ddab78cad4a7), src/Http/Controllers/OrderController.php ab0ed36120107db048f128affcec90b7d681b91a7d4b25302d8a2dc7dd94fe4b (replacing 3124b28b9b9dff8340757cf51fc508550f0fcf9ef6e93197d4a0d5cfc0ba15ba), src/Http/Controllers/RetailerController.php c32ba7605ee3cfc298272f5d0a4ad81b85403d0a474bf00acb6d0c8eb86c2c30 (replacing 16f6f73f8474e5c3b6deaf503e8690699693118d772dffdfa57efc9bd45e305c); with routes.php unchanged; and the frontend build index.html sha256 f6589dbab14dca19dd9a52bf73e7ccfbabb640946507c5bdd43db2fcc95dc57d — duplicate protection for Place order and Create retailer, failure messages that distinguish an uncertain outcome from session, permission and validation errors, the corrected error screen, and field errors shown at the City/Address field, with browser translation left as it is and with no change to roles, permissions, validation, authentication, company isolation, existing orders, retailers, stock, invoices, payments, P28d or the P29 report. Step 1 must confirm, read-only and fresh, the deployed state; if it fails, stop without backup or rollback. Step 2 must complete and verify the backup; every installed file must be mode 644; step 6 must pass in full on its single run. If a step fails after changes began, run tools/9_rollback.sh --check first and roll back only if it passes; never force a refused rollback. Do not change coupgrade.com or the CRM.**
