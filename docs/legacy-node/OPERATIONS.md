# Operations

Running, deploying and looking after the system.

---

## Requirements

Node 20+, npm 10+, PostgreSQL 17 (Docker Compose provides one on port 5433).

---

## Local development

```bash
npm install
docker compose up -d                     # Postgres on :5433
cp apps/api/.env.example apps/api/.env    # already filled in for local dev
npm run db:push                           # create the schema

npm run db:seed                           # OPTION A: demo book to explore
npm run db:reset -- --confirm             # OPTION B: empty, ready for real data

npm run dev                               # API :4000, web :5173
```

| Script | Does |
|---|---|
| `npm run dev` | both apps, watched |
| `npm run dev:api` / `dev:web` | one at a time |
| `npm run build` | shared → api → web |
| `npm run typecheck` | every workspace |
| `npm test` | 298 API tests |
| `npm run test:coverage` | with coverage |
| `npm run db:push` | apply schema without a migration file |
| `npm run db:seed` | demo data |
| `npm run db:reset -- --confirm` | erase everything, keep a usable shell |
| `npm run db:studio` | Prisma Studio |

---

## Environment

`apps/api/.env`:

| Variable | Default | Notes |
|---|---|---|
| `NODE_ENV` | `development` | |
| `PORT` | `4000` | |
| `DATABASE_URL` | — | **required** |
| `JWT_ACCESS_SECRET` | — | **required**, change for production |
| `JWT_REFRESH_SECRET` | — | **required**, must differ from the access secret |
| `JWT_ACCESS_EXPIRES_IN` | `15m` | keep short — it cannot be revoked |
| `JWT_REFRESH_EXPIRES_IN` | `30d` | revocable; stored hashed |
| `CORS_ORIGIN` | `http://localhost:5173` | comma-separated list |
| `BCRYPT_ROUNDS` | `10` | |
| `LOGIN_MAX_ATTEMPTS` | `5` | |
| `LOGIN_WINDOW_MINUTES` | `15` | |
| `UPLOAD_DIR` | `./storage/uploads` | must be writable and **backed up** |
| `PUBLIC_URL` | — | absolute base for links in generated content |
| `MAX_UPLOAD_BYTES` | `5242880` | 5 MB |

`apps/web/.env`: `VITE_API_URL` — the API base including `/api/v1`.

The API validates its environment at boot and refuses to start on a bad value,
rather than failing later on the first request that needs it.

---

## Starting from empty

```bash
npm run db:reset -- --confirm
```

> **If `--confirm` is rejected** with `Unknown cli config "--confirm"`, you are on
> an older copy where the root script did not forward arguments. Either use the
> environment variable, which always works:
>
> ```bash
> RESET_CONFIRM=yes npm run db:reset
> ```
>
> or run it directly from the API workspace:
>
> ```bash
> cd apps/api && npx tsx prisma/reset.ts --confirm
> ```

Erases every order, invoice, product, shop, user and master, then rebuilds the
four things the product cannot function without:

| Kept | Why |
|---|---|
| One organisation | every row is scoped by `tenantId` |
| One Super Admin | otherwise there is no way back in |
| GST rates 0/5/12/18/28 | `Product.taxRateId` is NOT NULL |
| Units PCS/BOX/CTN/KG/LTR | `Product.unitId` is NOT NULL |

Set your own identity at the same time:

```bash
COMPANY_NAME="Acme Distributors" \
COMPANY_SLUG=acme \
COMPANY_GSTIN=27AAPFU0939F1ZV \
COMPANY_STATE_CODE=27 \
ADMIN_NAME="Owner" \
ADMIN_EMAIL=owner@acme.com \
ADMIN_PHONE=9820011000 \
ADMIN_PASSWORD='ChangeMe@2026' \
  npm run db:reset -- --confirm
```

Guards: it refuses without `--confirm`, and refuses outright when
`DATABASE_URL` matches `prod|production|live` unless
`RESET_ALLOW_PRODUCTION=yes`. Deletes run child-first in a single transaction,
so a failure halfway leaves the book intact rather than partly erased.

**The GSTIN is left blank unless you supply one.** A plausible-looking
placeholder on a tax invoice is far more dangerous than an obviously missing
one. There is no in-app screen for this yet — see the [roadmap](../ROADMAP.md).

---

## Deploying

```bash
npm run build
```

Produces `apps/api/dist` (Node) and `apps/web/dist` (static files).

**Checklist**

- [ ] New `JWT_ACCESS_SECRET` and `JWT_REFRESH_SECRET`, different from each other
- [ ] `NODE_ENV=production` — this is what enables `trust proxy`. Behind a load
      balancer `req.ip` is otherwise always the proxy's address, which makes the
      login rate limiter useless
- [ ] `CORS_ORIGIN` set to the real web origin
- [ ] `DATABASE_URL` pointing at a database with automated backups
- [ ] `UPLOAD_DIR` on persistent, backed-up storage — **not** inside the
      container filesystem
- [ ] Company name and GSTIN set (see above)
- [ ] Demo logins removed or their passwords changed
- [ ] TLS terminated in front of the API; the refresh cookie is `Secure`

Serve `apps/web/dist` from any static host, with a catch-all rewrite to
`index.html` so client-side routes survive a refresh.

---

## Backups

Three things must be backed up together, or a restore is inconsistent:

1. **The database** — `pg_dump` on a schedule.
2. **`UPLOAD_DIR`** — product images live only on disk. The database stores the
   path, not the bytes.
3. **The `.env`** — losing `JWT_*` signs everyone out; losing `DATABASE_URL`
   details can lose the database.

Restore drill worth doing once before you rely on it: restore to a scratch
database, point a staging API at it, and confirm a product image still renders.
That is the step that catches a missing `UPLOAD_DIR` backup.

---

## Schema changes

Development uses `db:push`, which applies the schema without generating a
migration file. **Before the first production deployment, switch to
`prisma migrate`** — otherwise there is no ordered, reviewable history of schema
changes and no way to roll one back.

```bash
npx prisma migrate dev --name description-of-change   # authoring
npx prisma migrate deploy                             # applying
```

---

## Tests

```bash
npm test
```

298 API tests plus 26 browser tests, against a real Postgres. The suite creates
and manages its own `sfa_oms_test` database and refuses to run if
`DATABASE_URL` does not end in `/sfa_oms_test` — a guard added after a coverage
run from the wrong directory wrote 62 throwaway tenants into the development
database.

| Suite | Tests |
|---|---|
| `integration/incentives` | 28 |
| `integration/auth` | 27 |
| `integration/orders` | 24 |
| `integration/incentiveThresholds` | 21 |
| `integration/masters` | 20 |
| `integration/products` | 17 |
| `integration/uploads` | 17 |
| `integration/reports` | 16 |
| `integration/rbac` | 16 |
| `integration/documents` | 16 |
| `integration/visibility` | 13 |
| `integration/dashboard` | 12 |
| `integration/salesExecutives` | 12 |
| `integration/tenancy` | 11 |
| `integration/concurrency` | 6 |
| `integration/listing` | 6 |
| `unit/gst` | 19 |
| `unit/money` | 13 |
| `unit/events` | 4 |

The suite runs serially in a single fork because tests share one database. Two
pieces of harness exist purely to keep it deterministic:

- `TRUNCATE` between tests uses a `lock_timeout` and retries. It needs ACCESS
  EXCLUSIVE on every table, so it queues behind any transaction still rolling
  back — and with no timeout it waited out the whole 20-second test budget and
  failed whichever test happened to run next.
- One long-lived HTTP server for the whole run. `supertest(app)` starts a fresh
  ephemeral listener per request; thousands of those produce an occasional
  `socket hang up`.

---

## Troubleshooting

**Login fails for a retailer with "Online ordering is not enabled".**
`Retailer.allowDirectOrdering` is off. It defaults off by design, so switching
the portal off revokes access rather than hiding a menu.

**A new user gets 403 on everything.** An administrator-set password is
single-use. They must `POST /auth/change-password` first; the web app prompts
for this automatically.

**A dropdown is empty.** Use the resource's `/options` endpoint, not the list
endpoint with a large `perPage` — the cap is 100 and exceeding it returns 422.

**Images 404 after a redeploy.** `UPLOAD_DIR` was inside the container. Move it
to a mounted volume and restore from backup.

**Dashboard arrows show a large fall early in the month.** Month-to-date is
compared against the same number of days last month; a genuinely slow start
shows as a genuine fall.

**Exports return 429.** Exports have their own slower rate limiter.

---

## Known operational limits

- **Rate limiting (general and export) is in-memory.** Behind more than one
  instance each process keeps its own counter. Swap in a Redis store before
  scaling out. The *login* limiter is already table-backed and unaffected.
- **SSE subscribers are held in-process.** A second instance will not deliver
  events raised on the first. `lib/events.ts` funnels every publish through one
  function, so replacing it with Redis pub/sub is contained.
- **Uploads live on local disk.** No object storage, and no resizing — a 5 MB
  photograph is served at 5 MB to every device.
- **No email or SMS transport.** `forgot-password` returns the token in
  development only; password reset is administrative in practice.
