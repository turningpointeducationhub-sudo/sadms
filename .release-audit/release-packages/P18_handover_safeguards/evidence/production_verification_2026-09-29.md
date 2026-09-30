# P18 production verification — 2026-09-29 (server UTC)

No account identifiers or credentials are recorded here.

## Deployment
* Preflight 12:31:54Z: package SHA256SUMS OK; the 6 production files equal BASELINE_SHA256SUMS; modes 644.
* Backup 13:20:13Z: `~/sadms_release_backups/pre_p18_20260929_132013Z/` (6 files with modes, BACKUP_SHA256SUMS verified, LIVE_OTHER_HASHES for index.html/.htaccess).
* Staged `*.p18new` beside targets: SHA-256 6/6 OK, `php -l` 6/6 clean.
* Swap (tested order, 6 s pauses; each file hash-verified right after its rename): OrderStatus 13:20:41.448Z → OrderService, Auth, OrderFilter 13:20:47.457–.470Z → OrderController 13:20:53.479Z → routes 13:20:59.486Z. Log: `production_swap_log_2026-09-29.txt`. No staging leftovers.

## Unauthenticated checks (13:21Z)
* Live hashes = package: routes ebdbf802…, Auth 3b4a98b8…, OrderFilter 5c832e18…, OrderStatus b2e9d5a5…, OrderService 1c03dc7d…, OrderController a5b993be…; frontend index.html unchanged b84fd560…
* `php -l` on all 79 `src` files: 0 failures.
* `/` and `/login` 200; `/api/v1/auth/me`, `/api/v1/orders`, `/api/v1/driver/vehicle-plans`, `/api/v1/reports/sales` without a token → 401 JSON `UNAUTHORIZED`.

## Authenticated checks (owner, Mac Terminal, `post_deploy_readonly_check.sh`, existing Super Admin and Driver accounts)
* Result reported by the owner: **23 passed, 0 failed**.
* Driver: all 9 restricted routes → 403 (`/orders`, `/orders/{id}`, `/orders/{id}/invoice`, invoice/purchase-order/challan PDFs, `/orders/{id}/payments`, `/reports/sales`, `/reports/dimensions`).
* Driver: `/auth/me`, `/notifications`, own trip list and own trip detail → 200.
* Super Admin: all tested routes → 200 (orders list/detail, payments, challan, bill, invoice PDF, invoice, sales reports, dimensions, vehicle plans).
* A first attempt from the Claude Code `!` prompt stopped before sending credentials (no terminal for hidden input); nothing was signed in.

## Error log
* `~/.logs/error_log_sadms_shop` unchanged (size 14,647, last written 2026-09-28T04:52:38Z) at 13:21Z and again at 14:49:07Z.

## Sales Executive checks (2026-09-29, 18:39Z) — production UI **not** observed

No Sales Executive session was available to the developer: the executive's session exists only on their own phone
(single-device role). The browser extension was declined, and signing in elsewhere would sign the executive out, so it was not done.
No credentials were used, no session was extracted, no token was minted and nobody was impersonated.

| Check | Status | Evidence |
|---|---|---|
| S1 Dispatched/Out for Delivery: no Cancel or status buttons | **Verified locally / code-reviewed; production UI pending** | Deployed files = package (re-hashed 18:39Z). Isolated test on deployed-identical code: executive gets `allowedTransitions=[]` and 403 on cancel/forward, with nothing changed (`sales_executive_checks_isolated_2026-09-29.txt`); frontend test renders no Cancel/forward button for `[]` (`OrderDetailPage.roleActions.test.tsx`, 4/4). Production has 784 executive orders in these statuses |
| S2 Pending without invoice: Cancel, no Approved; Pending with invoice: no Cancel | **Verified locally / code-reviewed; production UI pending** | Isolated: Pending → `[CANCELLED]` only; Pending with a synthetic invoice → `[]`, cancel 403, approve 403, nothing changed (new checks S2x). Production: 27 executive Pending orders; 0 pre-dispatch orders with an invoice |
| S3 Order History scoped to own records | **Verified locally / code-reviewed; production UI pending** | Isolated: own list only; other executive's order and payments → 404 |
| S4 Payment / Collection Summary scoped | **Verified locally / code-reviewed; production UI pending** | `test_payment_report.php` check 6 (local full suite and PHP 8.2/MariaDB 11.8 rehearsal); controller unchanged by P18 and identical on production |
| S5 Sales Reports scoped | **Verified locally / code-reviewed; production UI pending** | Isolated: executive report excludes other executives' shops; `test_order_summary.php` check 7; controller identical on production |

Production observation since deployment: 0 cancellations by executives or retailers (13:21Z–18:39Z); error log unchanged.

## Pending
* Sales Executive **production UI** checks S1–S5 — pending; blocked only by access to the executive's own signed-in device.
* Retailer checks — **blocked**: the only retailer login is suspended (left unchanged); needs a real retailer portal login enabled by the client for normal use.
* Retailer browser checks — **pending** (no active retailer login exists on production).
* Cross-tenant separation — not checkable on production (one company); covered by isolated tests only.
