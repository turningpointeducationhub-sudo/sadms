# API route reference

Generated from `apps/api-php/src/routes.php` (the local, tested tree) on 2026-09-21. **Production may be behind:** until the release packages in `.release-audit/release-packages/` are deployed, production does not have `/company`, `.../close-remaining`, `.../returns` or `.../release-for-replan` (they return 404). Base URL: `https://sadms.shop/api/v1`. Responses are `{success, data, meta?}` or `{success:false, error:{code,message,details?}}`. Roles: `*` = any authenticated user; a route with no roles is public.

| Method | Path | Roles |
|---|---|---|
| POST | `/auth/login` | $auth, login |
| POST | `/auth/refresh` | $auth, refresh |
| POST | `/auth/logout` | $auth, logout |
| GET | `/auth/me` | * |
| POST | `/auth/logout-all` | * |
| POST | `/auth/change-password` | * |
| GET | `/masters/$resource/options` | SUPER_ADMIN, SALES_EXECUTIVE |
| GET | `/masters/$resource` | SUPER_ADMIN, SALES_EXECUTIVE |
| GET | `/masters/$resource/{id}` | SUPER_ADMIN, SALES_EXECUTIVE |
| POST | `/masters/$resource` | SUPER_ADMIN |
| PATCH | `/masters/$resource/{id}` | SUPER_ADMIN |
| DELETE | `/masters/$resource/{id}` | SUPER_ADMIN |
| GET | `/products` | SUPER_ADMIN, SALES_EXECUTIVE, RETAILER |
| GET | `/products/{id}` | SUPER_ADMIN, SALES_EXECUTIVE, RETAILER |
| POST | `/products` | SUPER_ADMIN |
| PATCH | `/products/{id}` | SUPER_ADMIN |
| POST | `/products/{id}/stock` | SUPER_ADMIN |
| GET | `/products/{id}/stock-movements` | SUPER_ADMIN |
| DELETE | `/products/{id}` | SUPER_ADMIN |
| GET | `/vehicles/options` | SUPER_ADMIN |
| GET | `/vehicles` | SUPER_ADMIN |
| GET | `/vehicles/{id}` | SUPER_ADMIN |
| POST | `/vehicles` | SUPER_ADMIN |
| PATCH | `/vehicles/{id}` | SUPER_ADMIN |
| DELETE | `/vehicles/{id}` | SUPER_ADMIN |
| GET | `/drivers/options` | SUPER_ADMIN |
| GET | `/drivers` | SUPER_ADMIN |
| GET | `/drivers/{id}` | SUPER_ADMIN |
| POST | `/drivers` | SUPER_ADMIN |
| PATCH | `/drivers/{id}` | SUPER_ADMIN |
| POST | `/drivers/{id}/reset-password` | SUPER_ADMIN |
| DELETE | `/drivers/{id}` | SUPER_ADMIN |
| GET | `/godowns/options` | SUPER_ADMIN |
| GET | `/godowns` | SUPER_ADMIN |
| GET | `/godowns/{id}` | SUPER_ADMIN |
| POST | `/godowns` | SUPER_ADMIN |
| PATCH | `/godowns/{id}` | SUPER_ADMIN |
| DELETE | `/godowns/{id}` | SUPER_ADMIN |
| GET | `/vehicle-plans/eligible-orders` | SUPER_ADMIN |
| GET | `/vehicle-plans` | SUPER_ADMIN |
| GET | `/vehicle-plans/{id}` | SUPER_ADMIN |
| GET | `/vehicle-plans/{id}/delivery-events` | SUPER_ADMIN |
| POST | `/vehicle-plans` | SUPER_ADMIN |
| PATCH | `/vehicle-plans/{id}` | SUPER_ADMIN |
| POST | `/vehicle-plans/{id}/orders` | SUPER_ADMIN |
| DELETE | `/vehicle-plans/{id}/orders/{orderId}` | SUPER_ADMIN |
| POST | `/vehicle-plans/{id}/orders/{orderId}/release-for-replan` | SUPER_ADMIN |
| PATCH | `/vehicle-plans/{id}/sequence` | SUPER_ADMIN |
| PATCH | `/vehicle-plans/{id}/stops/sequence` | SUPER_ADMIN |
| POST | `/vehicle-plans/{id}/plan` | SUPER_ADMIN |
| POST | `/vehicle-plans/{id}/reopen` | SUPER_ADMIN |
| POST | `/vehicle-plans/{id}/cancel` | SUPER_ADMIN |
| POST | `/vehicle-plans/{id}/dispatch` | SUPER_ADMIN |
| POST | `/vehicle-plans/{id}/complete` | SUPER_ADMIN |
| GET | `/driver/vehicle-plans` | DRIVER |
| GET | `/driver/vehicle-plans/{id}` | DRIVER |
| POST | `/driver/vehicle-plans/{id}/stops/{stopId}/arrived` | DRIVER |
| POST | `/driver/vehicle-plans/{id}/orders/{orderId}/delivered` | DRIVER |
| POST | `/driver/vehicle-plans/{id}/orders/{orderId}/failed` | DRIVER |
| POST | `/driver/vehicle-plans/{id}/orders/{orderId}/skipped` | DRIVER |
| POST | `/driver/vehicle-plans/{id}/orders/{orderId}/evidence` | DRIVER |
| POST | `/driver/evidence/{evidenceId}/finalize` | DRIVER |
| GET | `/driver/vehicle-plans/{id}/orders/{orderId}/delivered-event` | DRIVER |
| GET | `/evidence/{evidenceId}/view` | SUPER_ADMIN, DRIVER |
| GET | `/vehicle-plans/{id}/orders/{orderId}/pod-evidence` | SUPER_ADMIN |
| GET | `/orders/{orderId}/pod-evidence` | SUPER_ADMIN |
| GET | `/orders/{id}/delivery-reconciliation` | SUPER_ADMIN |
| POST | `/orders/{id}/delivery-reconciliation/close-remaining` | SUPER_ADMIN |
| POST | `/orders/{id}/delivery-reconciliation/returns` | SUPER_ADMIN |
| GET | `/orders/{id}/credit-notes` | SUPER_ADMIN |
| POST | `/orders/{id}/credit-notes` | SUPER_ADMIN |
| GET | `/orders/{id}/credit-notes/{creditNoteId}/document.pdf` | SUPER_ADMIN |
| GET | `/retailers/options` | SUPER_ADMIN, SALES_EXECUTIVE |
| GET | `/retailers` | SUPER_ADMIN, SALES_EXECUTIVE |
| GET | `/retailers/{id}` | SUPER_ADMIN, SALES_EXECUTIVE, RETAILER |
| POST | `/retailers` | SUPER_ADMIN, SALES_EXECUTIVE |
| PATCH | `/retailers/{id}` | SUPER_ADMIN, SALES_EXECUTIVE |
| POST | `/retailers/{id}/addresses` | SUPER_ADMIN, SALES_EXECUTIVE |
| DELETE | `/retailers/{id}` | SUPER_ADMIN |
| GET | `/sales-executives/options` | SUPER_ADMIN, SALES_EXECUTIVE |
| GET | `/sales-executives/me/beat-today` | SALES_EXECUTIVE |
| GET | `/sales-executives/beat-ownership` | SUPER_ADMIN |
| POST | `/sales-executives/me/beat-change-requests` | SALES_EXECUTIVE |
| GET | `/sales-executives/beat-change-requests` | SUPER_ADMIN |
| PATCH | `/sales-executives/beat-change-requests/{id}/approve` | SUPER_ADMIN |
| PATCH | `/sales-executives/beat-change-requests/{id}/reject` | SUPER_ADMIN |
| GET | `/sales-executives` | SUPER_ADMIN |
| GET | `/sales-executives/{id}` | SUPER_ADMIN |
| POST | `/sales-executives` | SUPER_ADMIN |
| PATCH | `/sales-executives/{id}` | SUPER_ADMIN |
| POST | `/sales-executives/{id}/reset-password` | SUPER_ADMIN |
| DELETE | `/sales-executives/{id}` | SUPER_ADMIN |
| GET | `/orders/queue/pending` | SUPER_ADMIN |
| GET | `/orders` | * |
| GET | `/orders/{id}` | * |
| POST | `/orders` | * |
| POST | `/orders/{id}/status` | * |
| GET | `/orders/{id}/invoice` | * |
| POST | `/orders/{orderId}/rate-requests` | SALES_EXECUTIVE |
| GET | `/orders/{orderId}/rate-requests` | SUPER_ADMIN, SALES_EXECUTIVE |
| GET | `/rate-requests` | SUPER_ADMIN |
| PATCH | `/rate-requests/{id}/approve` | SUPER_ADMIN |
| PATCH | `/rate-requests/{id}/reject` | SUPER_ADMIN |
| GET | `/orders/{orderId}/payments` | * |
| POST | `/orders/{orderId}/payments` | SUPER_ADMIN, SALES_EXECUTIVE |
| GET | `/payments` | SUPER_ADMIN, SALES_EXECUTIVE |
| POST | `/payments/{paymentId}/reverse` | SUPER_ADMIN |
| GET | `/dashboard/summary` | SUPER_ADMIN, SALES_EXECUTIVE |
| GET | `/dashboard/my-orders` | RETAILER |
| GET | `/dashboard/sales-trend` | SUPER_ADMIN, SALES_EXECUTIVE |
| GET | `/dashboard/top-performers` | SUPER_ADMIN, SALES_EXECUTIVE |
| GET | `/dashboard/target-progress` | SUPER_ADMIN, SALES_EXECUTIVE |
| GET | `/attendance/today` | SUPER_ADMIN, SALES_EXECUTIVE |
| GET | `/attendance/history` | SUPER_ADMIN, SALES_EXECUTIVE |
| POST | `/attendance/punch-in` | SALES_EXECUTIVE |
| POST | `/attendance/punch-out` | SALES_EXECUTIVE |
| POST | `/attendance/targets` | SUPER_ADMIN |
| GET | `/reports/dimensions` | * |
| GET | `/reports/sales` | * |
| GET | `/reports/sales/export.csv` | SUPER_ADMIN, SALES_EXECUTIVE |
| GET | `/reports/sales/export.xlsx` | SUPER_ADMIN, SALES_EXECUTIVE |
| GET | `/reports/payment-summary` | SUPER_ADMIN, SALES_EXECUTIVE |
| GET | `/reports/vehicle-plan-summary` | SUPER_ADMIN |
| GET | `/reports/vehicle-plan-summary/export.xlsx` | SUPER_ADMIN |
| GET | `/order-summary/export.xlsx` | SUPER_ADMIN |
| GET | `/incentives/rules/options` | SUPER_ADMIN |
| GET | `/incentives/rules` | SUPER_ADMIN |
| GET | `/incentives/rules/{id}` | SUPER_ADMIN |
| GET | `/incentives/rules/{id}/slabs` | SUPER_ADMIN |
| POST | `/incentives/rules` | SUPER_ADMIN |
| PATCH | `/incentives/rules/{id}` | SUPER_ADMIN |
| DELETE | `/incentives/rules/{id}` | SUPER_ADMIN |
| GET | `/incentives/calculate` | SUPER_ADMIN, SALES_EXECUTIVE |
| GET | `/incentives/bag-summary` | SUPER_ADMIN, SALES_EXECUTIVE |
| GET | `/documents/orders/{id}/invoice.pdf` | * |
| GET | `/documents/orders/{id}/purchase-order.pdf` | * |
| GET | `/documents/orders/{id}/challan.pdf` | * |
| POST | `/tally-agent/poll` | agent token (see note) |
| POST | `/tally-agent/results` | agent token (see note) |
| GET | `/tally-sync/status` | SUPER_ADMIN |
| PATCH | `/tally-sync/settings` | SUPER_ADMIN |
| POST | `/tally-sync/plan` | SUPER_ADMIN |
| GET | `/tally-sync/test-file.xml` | SUPER_ADMIN |
| GET | `/tally-sync/jobs` | SUPER_ADMIN |
| POST | `/tally-sync/jobs/retry-failed` | SUPER_ADMIN |
| GET | `/tally-sync/jobs/{id}` | SUPER_ADMIN |
| POST | `/tally-sync/jobs/{id}/retry` | SUPER_ADMIN |
| POST | `/tally-sync/jobs/{id}/skip` | SUPER_ADMIN |
| PATCH | `/tally-sync/jobs/{id}/tally-name` | SUPER_ADMIN |
| POST | `/tally-sync/agent-tokens` | SUPER_ADMIN |
| POST | `/tally-sync/agent-tokens/{id}/revoke` | SUPER_ADMIN |
| GET | `/company` | SUPER_ADMIN |
| PATCH | `/company` | SUPER_ADMIN |
| POST | `/files/images` | SUPER_ADMIN, SALES_EXECUTIVE |
| GET | `/events` | * |
| GET | `/masters/{resource}/options` | SUPER_ADMIN, SALES_EXECUTIVE |
| GET/POST/PATCH/DELETE | `/masters/{resource}[/{id}]` | SUPER_ADMIN (reads: + SALES_EXECUTIVE) |

**Tally sync (local build 2026-11-21, not deployed — `docs/TALLY_SYNC.md`).** The two `/tally-agent` routes declare no
roles in the route table because they do not take a user session: `TallyAgentController` authenticates the agent's own
revocable token (`Authorization: Bearer tly_…`, stored as SHA-256) and scopes everything to that token's tenant. A user
JWT does not open them, and an agent token does not open any other route.
