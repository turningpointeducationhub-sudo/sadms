# Deployment

Getting the project onto another machine — from "run it in VS Code on my other
laptop" through to "it runs unattended on a server".

---

## The three things that always break first

Whatever route you take, these are the ones that catch people. Everything else
is ordinary Node deployment.

### 1. `VITE_API_URL` is baked in at **build** time

The web app is compiled to static files. `VITE_API_URL` is substituted into the
bundle by `npm run build` — it is **not** read at runtime.

Build with `http://localhost:4000/api/v1` and every visitor's browser will try
to reach *their own* machine on port 4000. It works perfectly on the build
machine and fails for everyone else, which is why it is so often diagnosed late.

Set it to an address the **browser** can reach, then build.

### 2. `CORS_ORIGIN` is an allow-list

The API refuses any browser origin not named in it. Change the address the web
app is served from and you must add it here, or every request fails with a CORS
error that the browser reports and the server log does not.

Comma-separated for more than one:

```
CORS_ORIGIN=http://192.168.1.9:5173,https://sfa.mycompany.com
```

### 3. The dev web server has to be told to leave localhost

Vite binds loopback-only by default, so the dev server is invisible to other
devices even though the **API** already listens on every interface (`*:4000`) —
which makes the failure look like a CORS or config problem rather than a binding
one.

`apps/web/vite.config.ts` now sets `server.host: true`, so this is handled. It
lives in the config rather than as a `--host` flag because the flag has to
survive two levels of npm workspace forwarding and silently does not:

```bash
npm run dev:web -- --host     # does NOT reach vite
```

---

## Prerequisites

| Requirement | Version | Notes |
|---|---|---|
| Node.js | 20 or newer | LTS recommended; developed on 25 |
| npm | 10 or newer | ships with Node |
| PostgreSQL | 17 | 15+ works; 17 is what is tested |
| RAM | 1 GB minimum | 2 GB comfortable with Postgres on the same box |
| Disk | 5 GB + your images | uploads grow with the catalogue |

Postgres may be a container, a system package or a managed service. Nothing in
the app cares which.

---

## Running the project on a second laptop (VS Code)

For testing the code itself on another machine, not for serving users.

### What that laptop needs

| | Why |
|---|---|
| **Node.js 20+** | the project refuses to start on older versions |
| **Docker Desktop** | easiest way to get PostgreSQL 17. Or install Postgres 17 directly |
| **VS Code** | any editor really |
| **Git** *(optional)* | only if you clone rather than copy a folder |

Nothing else. No global npm packages, no Prisma CLI — everything is local to
the project.

### Getting the code across

**Do not copy `node_modules`.** It is 559 MB and contains binaries compiled for
the machine that installed them — this checkout carries `darwin-arm64` builds of
esbuild and the Prisma query engine. On a Windows or Intel laptop they simply
will not load, and the error points at the library rather than at the cause.

Either clone with Git, or zip the folder **excluding** `node_modules`, `dist`
and `.git`. That is about 2 MB instead of 560 MB.

```bash
# from the parent directory
zip -r sfa-oms.zip sfa-oms -x '*/node_modules/*' '*/dist/*' '*/.git/*'
```

### On the second laptop

```bash
cd sfa-oms
node scripts/setup.mjs     # creates both .env files and generates JWT secrets
npm install                # a few minutes; also runs prisma generate
docker compose up -d       # PostgreSQL on 5433
npm run db:push            # create the tables
npm run db:reset -- --confirm     # empty system  (or: npm run db:seed for demo data)
npm run dev                # API :4000, web :5173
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

Open **http://localhost:5173**, sign in as `admin@sfa.test` / `Admin@12345`.

### Why `scripts/setup.mjs` exists

`.env` is gitignored, and `.env.example` ships with **blank JWT secrets** —
committing a working secret is how a development key ends up in production. But
the API validates its environment at boot, so copying the example by hand fails
straight away with:

```
Invalid environment configuration:
  - JWT_ACCESS_SECRET: JWT_ACCESS_SECRET must be at least 32 characters
  - JWT_REFRESH_SECRET: JWT_REFRESH_SECRET must be at least 32 characters
```

The script generates two distinct 64-character secrets and fills them in. It
only creates files that are missing, so re-running it is safe; `--force`
recreates them, which is also how you reset a machine back to localhost defaults
after pointing it at a LAN address.

### If you copied the folder rather than cloning

A zip carries `.env` with it, including any host-specific values. Run

```bash
node scripts/setup.mjs --force
```

on the second laptop to rewrite both files with localhost defaults and fresh
secrets. Otherwise its web app may still be trying to reach the *first* laptop's
address.

### Things that catch people

- **`npm install` must run on that machine.** Native binaries, per platform.
- **Docker must be running**, not just installed, before `docker compose up -d`.
- **Port 5433, not 5432.** Chosen so it does not collide with a Postgres already
  installed on the machine.
- **Each laptop has its own database.** Data does not follow the code. Use
  `db:seed` if you want something to look at immediately.
- **Fresh JWT secrets invalidate existing sessions.** Expected — sign in again.
- **Windows:** run the commands in PowerShell or the VS Code terminal. Everything
  above is cross-platform; only the `zip` line is Unix-specific.

---

## Option A — another machine on your network

For letting the office use it while you are still evaluating. Not for real
business data over the internet.

**On the machine that will host it:**

```bash
# 1. Prerequisites
node -v            # must be 20+
docker -v          # or install PostgreSQL 17 directly

# 2. Get the code across, then
cd sfa-oms
npm install
docker compose up -d
cp apps/api/.env.example apps/api/.env
```

**3. Find the host's LAN address**

```bash
ipconfig getifaddr en0     # macOS
hostname -I | awk '{print $1}'   # Linux
ipconfig                   # Windows — look for IPv4 Address
```

Say it is `192.168.1.9`.

**4. Point both apps at that address, not localhost**

`apps/api/.env`:
```
CORS_ORIGIN=http://192.168.1.9:5173,http://localhost:5173
```

`apps/web/.env`:
```
VITE_API_URL=http://192.168.1.9:4000/api/v1
```

Keeping `localhost` in the CORS list means the host machine still works too.

**5. Create the schema and start**

```bash
npm run db:push
npm run db:reset -- --confirm      # or db:seed for the demo book
npm run dev                        # vite.config.ts already binds all interfaces
```

Others reach it at **http://192.168.1.9:5173**.

**Also check:** the host's firewall allows inbound 4000 and 5173. macOS will
prompt the first time; on Linux use `ufw allow 4000,5173/tcp`.

### What is wrong with this for real use

- **The LAN IP can change.** Most routers hand out DHCP leases; when it changes,
  the baked-in `VITE_API_URL` is wrong and the app stops working. Reserve a
  static lease for the host.
- **No HTTPS.** Passwords and tokens cross the network in clear text. Acceptable
  on a trusted office LAN for evaluation; not acceptable otherwise.
- **`npm run dev` is a development server.** It is slower, rebuilds constantly,
  and stops when you close the terminal.

---

## Option B — a proper server (recommended for real use)

A small VPS is enough: 2 vCPU / 2 GB RAM handles a distributor's book
comfortably. Any provider — DigitalOcean, Hetzner, AWS Lightsail, or a machine
in your own office with a static IP.

### Prerequisites

- Ubuntu 22.04+ (or similar), with sudo
- A **domain name** pointing at the server — needed for HTTPS
- Ports 80 and 443 open; **4000 and 5432 closed to the internet**
- Node 20+, PostgreSQL 17, nginx, and a process manager (pm2 or systemd)

### Shape

```
                    ┌──────────── nginx (443, TLS) ────────────┐
browser ── https ──▶│  /            → apps/web/dist (static)   │
                    │  /api/v1/...  → proxy to 127.0.0.1:4000  │
                    └──────────────────────────────────────────┘
                                          │
                              Node API ───┴──▶ PostgreSQL (localhost only)
```

Serving both from **one origin** removes the CORS problem entirely and means
the browser only ever needs port 443.

### Steps

**1. Install**

```bash
sudo apt update
sudo apt install -y nginx postgresql-17
curl -fsSL https://deb.nodesource.com/setup_20.x | sudo -E bash -
sudo apt install -y nodejs
sudo npm install -g pm2
```

**2. Database**

```bash
sudo -u postgres createuser --pwprompt sfa
sudo -u postgres createdb --owner=sfa sfa_oms
```

Leave Postgres listening on localhost only. It has no reason to be exposed.

**3. Configure**

`apps/api/.env`:
```
NODE_ENV=production
PORT=4000
DATABASE_URL=postgresql://sfa:PASSWORD@localhost:5432/sfa_oms
JWT_ACCESS_SECRET=<64 random characters>
JWT_REFRESH_SECRET=<a different 64 random characters>
CORS_ORIGIN=https://sfa.mycompany.com
UPLOAD_DIR=/var/lib/sfa/uploads
PUBLIC_URL=https://sfa.mycompany.com
```

Generate secrets properly — `openssl rand -base64 48` — and never reuse the
development ones.

`apps/web/.env`:
```
VITE_API_URL=https://sfa.mycompany.com/api/v1
```

Same origin as the site, so nginx proxies it and CORS never applies.

**4. Build and start**

```bash
npm ci
npm run build
npm run db:push                    # first time only; see Operations re: migrations
npm run db:reset -- --confirm      # creates your organisation and admin

sudo mkdir -p /var/lib/sfa/uploads && sudo chown $USER /var/lib/sfa/uploads

pm2 start apps/api/dist/server.js --name sfa-api
pm2 save && pm2 startup            # survives reboot
```

**5. nginx**

```nginx
server {
    listen 80;
    server_name sfa.mycompany.com;

    root /home/deploy/sfa-oms/apps/web/dist;
    index index.html;

    # Client-side routes must fall back to index.html, or refreshing on
    # /orders/123 returns a 404 from nginx.
    location / {
        try_files $uri $uri/ /index.html;
    }

    location /api/v1/ {
        proxy_pass http://127.0.0.1:4000;
        proxy_set_header Host              $host;
        proxy_set_header X-Real-IP         $remote_addr;
        proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;

        # The SSE stream must not be buffered or the browser sees nothing
        # until the buffer happens to flush.
        proxy_buffering off;
        proxy_read_timeout 24h;
    }

    client_max_body_size 6M;   # image uploads are capped at 5 MB
}
```

Two lines there are load-bearing and easy to miss: `proxy_buffering off`
(without it live order updates never arrive) and `client_max_body_size`
(nginx's default of 1 MB rejects a 5 MB image before Node ever sees it, with a
generic 413).

**6. HTTPS**

```bash
sudo apt install -y certbot python3-certbot-nginx
sudo certbot --nginx -d sfa.mycompany.com
```

Certbot rewrites the config for 443 and renews automatically.

`NODE_ENV=production` also switches on `trust proxy`, so `req.ip` becomes the
real client address rather than nginx's — without it the login rate limiter sees
every attempt as coming from one IP and is useless.

**7. Backups**

Three things, together, or a restore is inconsistent:

```bash
pg_dump -U sfa sfa_oms | gzip > backup-$(date +%F).sql.gz
tar czf uploads-$(date +%F).tar.gz /var/lib/sfa/uploads
cp apps/api/.env env-backup
```

The database stores an image's *path*, not its bytes. A database-only backup
restores a catalogue of broken images.

---

## Option C — cPanel shared hosting

**Honest answer: usually not viable, and I would not recommend trying.**

This is a Node.js + PostgreSQL application. Typical shared hosting gives you PHP
and MySQL. Even where cPanel offers "Setup Node.js App", you generally hit:

| Need | Typical shared hosting |
|---|---|
| PostgreSQL 17 | MySQL only |
| A long-running process | processes killed when idle |
| SSE held open for hours | proxy timeouts of 30–60s |
| Writable persistent upload directory | often wiped or quota-limited |
| `npm ci` with native modules | frequently unavailable |

If you are committed to cPanel, check with the host that you can have
**PostgreSQL**, **a persistent Node process** and **WebSocket/SSE passthrough**
before spending time on it. If any of the three is missing, the honest options
are a VPS (Option B — about the same monthly cost as decent shared hosting) or a
platform like Railway, Render or Fly.io that runs Node and Postgres natively.

---

## Pre-flight checklist

Before letting real people use it:

- [ ] `NODE_ENV=production`
- [ ] Fresh `JWT_ACCESS_SECRET` and `JWT_REFRESH_SECRET`, different from each other
- [ ] `CORS_ORIGIN` is the real site origin
- [ ] `VITE_API_URL` set **before** `npm run build`
- [ ] HTTPS working; HTTP redirects to it
- [ ] Postgres not reachable from the internet
- [ ] `UPLOAD_DIR` on persistent storage, outside the code directory
- [ ] `client_max_body_size` at least 6M
- [ ] `proxy_buffering off` on the API location
- [ ] Automated database **and** uploads backup, with one restore rehearsed
- [ ] `admin@sfa.test` renamed or its password changed
- [ ] Company name and GSTIN set — it prints on every tax invoice
- [ ] Switch from `db:push` to `prisma migrate` (see [Operations](./OPERATIONS.md))

---

## Verifying it works from another device

From a second machine on the same network:

```bash
curl -i http://<host>:4000/api/v1/auth/login    # expect 401, not a timeout
```

A **401 means reachable** — the endpoint is answering, it just has no
credentials. A hang or "connection refused" means a firewall or a bind-address
problem, not an application one.

Then open the site in a browser and check the **network tab**: requests should
go to the address you set in `VITE_API_URL`. If they are going to `localhost`,
the build was made with the wrong value — rebuild, do not patch.
