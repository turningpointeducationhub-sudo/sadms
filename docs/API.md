# API

The authoritative route table is **[API-ROUTES.md](API-ROUTES.md)** (generated from `apps/api-php/src/routes.php`). The previous hand-written reference described the earlier Node implementation and is archived as `legacy-node/API.md`; do not rely on it.

Conventions: base URL `https://sadms.shop/api/v1`; JSON bodies; `Authorization: Bearer <access token>` (15-minute access token, refresh cookie); responses `{success, data, meta?}` or `{success:false, error:{code,message,details?}}`; 401 = not signed in, 403 = role not permitted, 404 = no such route (also what a **not-yet-released** feature returns), 409 = conflict/idempotency clash, 422 = validation or business rule.
