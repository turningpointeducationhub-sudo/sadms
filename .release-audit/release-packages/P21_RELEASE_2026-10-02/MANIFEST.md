# P21 RELEASE 2026-10-02 — P20 + P21 + P21a + P21b (deployment bundle)

**DEPLOYED 2026-10-02 (index switched 03:58:17Z, M10 03:51:49Z) — see DEPLOYMENT_LOG.md. Approved by the owner 2026-10-02** (phone-tested P20/P21/P21a; P21b rule approved). Backend + database migration +
frontend. Earlier packages (P20, P21_driver_delivery_outcomes, P21b_PROPOSAL) are preserved unchanged; this bundle is the
one to deploy. Deployment log: `DEPLOYMENT_LOG.md` (this folder) and the shared `../DEPLOYMENT_LOG.md`.

## Contents
| Part | What | Identity |
|---|---|---|
| P20 | notifications under the header, reserved space, one success slot | frontend |
| P21 | Delivered screen: Full / Partial / Cancel Delivery; payment UPI/Cash/Cheque/Balance; office "Driver deliveries" card; cheque clear/bounce | backend + M10 + frontend |
| P21a | business UPI QR + UPI ID (Admin → Company Settings → UPI payment details); "Payment responsible person" | backend + frontend + npm dep `qrcode-generator` 2.0.4 |
| P21b | pending driver cheques reserve their amount against office/SE Add Payment; uncovered balance stays collectible; clearing records exactly one payment; a genuinely bounced cheque releases the reservation | backend (`PaymentService`, `DeliveryCollectionService`) |
| P21b display | delivery card shows **Reversed** when the linked Cash/UPI/cleared-cheque payment was reversed (derived from the payment; history and balances unchanged) | backend read + frontend |

* **Migration M10** `migrations/2026_10_02_driver_delivery_collections.sql` — additive, idempotent: table `delivery_collections`;
  `delivery_events.delivery_outcome`, `delivery_outcome_reason`. P21a uses the existing `settings` table (no migration).
* **Backend** `backend/files/` — 9 files (`DEPLOY_FILES.sha256`): NEW `src/Domain/DeliveryCollectionService.php`,
  `src/Domain/PaymentSettings.php`, `src/Http/Controllers/DeliveryOutcomeController.php`,
  `src/Http/Controllers/PaymentSettingsController.php`; CHANGED `src/Domain/OrderService.php`, `src/Domain/PaymentService.php`,
  `src/Domain/DriverPortalService.php`, `src/Http/Controllers/DriverPortalController.php`, `src/routes.php`.
  Expected production baseline (P18) for the 5 changed files: `backend/EXPECTED_PRODUCTION_BASELINE.sha256` — verified
  identical on production at preflight. Patches in `backend/patches/`.
* **Frontend** `frontend_candidate/dist/` — 146 files, **`index.html` `58a040ed730787ef6f6d84b62bbd323525af30546b1785c2682b744da2976bf4`**
  (= the phone-tested build `0d5cf588…` + the "Reversed" card label only). Upload **119** (`UPLOAD_LIST_new_assets.txt`),
  23 already identical on the server (`ALREADY_ON_ORIGIN.txt`), **3 debug maps preserved, never overwritten**
  (`KEEP_ON_ORIGIN_sourcemaps.txt`) — computed against the live listing taken at preflight 2026-10-01T22:44:35Z.
* Tests not deployed (`backend_tests/`, `frontend_test/`); test harness `tools/`.

## Verification before deployment (local, synthetic data)
| Check | Result |
|---|---|
| Backend regression suite (75 files) | **75/75, 1,528 assertions** |
| P21 API end-to-end (MariaDB 11.8, real HTTP/logins) | **32/32** (incl. P21b reservation and reversed-label checks) |
| **P21b concurrency** (`tools/p21b_concurrency.mjs`, 15 rounds × 5 races, 4 PHP workers, READ-COMMITTED like production) | **309/309**: driver cheque vs office payment never both accepted; office payment vs clearing — office never wins over a pending cheque, exactly one payment; 3 simultaneous clears → one payment; bounce vs payment; partial cheque vs SE payment; global invariant *active payments + pending cheques ≤ invoice* held for every order. Locking: every path takes the `orders` row lock first (`PaymentService::create`, driver `completeDelivery`, `clearCheque`/`bounceCheque`). |
| Frontend | **78 files / 890 tests**, `tsc` clean, production build clean |
| Browser, plain-HTTP Wi-Fi preview | mobile flow **98/98**; UPI QR (pixel-decoded) **79/79** |

Note (not production): under MariaDB's REPEATABLE-READ + snapshot isolation a losing driver submit got HTTP 500 (error
1020, rolled back, nothing written). Production runs **READ-COMMITTED** (verified) where the same race returns a clean
"review again" (409). If the database isolation level is ever changed, revisit this.

## Deployment order (as executed — see DEPLOYMENT_LOG.md)
1. Preflight (read-only): index `b84fd560…`; 5 backend files = P18 baseline; 4 new files absent; M10 objects absent;
   `settings` + `uq_settings(tenant_id,key)` present; PHP 8.2.33; fresh asset listing.
2. Backups in `~/sadms_release_backups/pre_p21_<UTC>/` (mode 700): full DB dump (`--single-transaction`, gzip, verified),
   `src/` tarball, full `public_html` copy + sha256 manifest, and the 5 to-be-replaced backend files individually.
3. M10 (credentials from the server's `.env`, never printed); verify objects.
4. Backend: stage 9 files, verify hashes, `php -l`; install new files → changed services/controllers → `routes.php` LAST
   (each by staged copy + atomic `mv`, ≥5 s apart: opcache revalidate 2 s). Old frontend keeps working (additive API).
5. Frontend: stage 119 assets, verify hashes, move in (none pre-exist), HTTP 200 each; `index.html` LAST (atomic rename).
6. Post-deploy (non-destructive): deployed hashes = package; public `index.html` + every referenced asset; new routes answer
   401 unauthenticated (registered); `verify_p21_readonly.php` (READ ONLY, rolled back); error log; DB counts unchanged.
   Owner: `post_deploy_readonly_check.sh` (signed-in admin + driver; GETs + one read-only quote).

## Rollback (data-safe)
* **Never drop `delivery_collections` or erase its rows.** Payments written by P21 are ordinary `payments` rows and stay valid.
* **Frontend only:** restore `index.html` from the backup (`b84fd560…`); all its assets are still on the server.
* **Backend:** before restoring old code, list pending cheques —
  `SELECT order_id, amount, reference FROM delivery_collections WHERE status='CHEQUE_PENDING';` — old code cannot see them, so
  each must be resolved (cleared/bounced) first or tracked by hand to avoid a second collection. Then restore the 5
  changed files from the backup, `routes.php` FIRST, and remove the 4 new files after `routes.php`. Leave M10 in place
  (older code ignores it). If only a frontend issue: roll back the frontend alone.

## After deployment — owner
Admin → **Company Settings** (`/settings/company`) → **UPI payment details** → enter the business's own receiving UPI ID
(e.g. `name@bankhandle`) and the payee name exactly as registered for UPI → **Save UPI details**. Until then drivers see
"Business UPI details are not configured—contact Admin" (Cash/Cheque/Balance work). Verify by opening the UPI option on a
driver phone and scanning (without paying) that the payee/amount match.

Deferred (unchanged, not part of this release): cash handover step, UPI verification, cancel-then-retry same trip,
cheque payment date convention, office processing of unaccepted goods.
