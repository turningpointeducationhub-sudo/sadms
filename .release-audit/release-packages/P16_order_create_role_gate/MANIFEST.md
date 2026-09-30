# P16 — Order placement role gate (DRIVER cannot place orders)

**Status: DEPLOYED 2026-09-28T08:15:57Z** (server UTC), verified read-only — see `DEPLOYMENT_LOG.md` "P16". Backup `~/sadms_release_backups/pre_p16_20260928_081557Z/`.

## Defect (reproduced)
`POST /orders` is registered for every authenticated role (`['*']`, `src/routes.php`); the live front controller treats
`'*'` as "any signed-in role". `OrderController::store()` scoped RETAILER (own shop) and SALES_EXECUTIVE (assigned
shops) but had **no rule for DRIVER** — a role added in Vehicle Planning 5A (2026-09-06), after the route was opened.
A driver login could place a PENDING order for **any** shop; `OrderService::create()` books it to that shop's sales
executive (their sales, target credit and incentive) with `placed_by` = the driver. Reproduced over real HTTP: the
driver request returned 201 and created an order.

**Production exposure:** latent — of 1,052 production orders, 7 were placed by SUPER_ADMIN and 1,045 by sales
executives, none by a driver (read-only, 2026-09-28). No data correction needed. The driver UI has no New Order screen.

## Fix (one file, 7 lines)
`src/Http/Controllers/OrderController.php`: at the start of `store()`, refuse any role other than SUPER_ADMIN,
SALES_EXECUTIVE, RETAILER with 403 "Your role cannot place orders." `routes.php` unchanged (route table hash
`c5aaa4d0…` preserved). No schema, frontend, capability or data change.

| File | sha256 |
|---|---|
| live `src/Http/Controllers/OrderController.php` (baseline) | `b081a5cae187f3959c1ae9bd9f78cce5a830e93d60b56d174e3d0fbabc3147e9` |
| `files/src/Http/Controllers/OrderController.php` (P16) | `028b64d3685ed347df4d5b57715058fec923f70b44450016c2f6a9c380c2c887` |
| `patches/OrderController.php.diff_from_live` | verified to reproduce the P16 file from the live copy |

## Verification
* `tests/test_order_create_role_gate.php` (+ router registering the routes exactly as `src/routes.php`; the test
  refuses to run if that registration changes): G1 driver → 403 for any shop, nothing written; G2 admin 201 (booked to
  the shop's executive); G3 executive own 201 / colleague's 403; G4 retailer own 201 / other 403; G5 driver status
  change still 403. **Fixed: 5/5 local (MySQL) and 5/5 PHP 8.2.33 + MariaDB 11.8.9. Live controller (negative
  control, MariaDB): G1 FAILS, G2–G5 pass.**
* Test extended to 7 checks (G6 unauthenticated 401; G7 another tenant's admin/executive refused, nothing written):
  7/7 local and PHP 8.2 + MariaDB; live controller fails only G1.
* Full backend sweeps with the fix: one run had 1 failing check in `test_vehicle_plan_stops.php` (assertion not
  captured — **unidentified, not confirmed unrelated**); then two logged sequential sweeps **74/74, 1,418 assertions
  each**, stops 27/27, plus 13/13 isolated runs. Runner now prints failing assertions. Before the fix: 73/73, 1,410.
  Frontend (unchanged): 874/874, `tsc` clean.

## Deployment (when approved)
Verify live hash = baseline (drift → STOP); back up the file; stage + `php -l` + hash check; atomic rename. Read-only
check afterwards: file hash, `php -l`, `/api/v1/orders` 401 unauthenticated. No authenticated test order is created.

## Rollback
Restore the backed-up file (atomic rename). Compatible in both directions; nothing is stored differently.
