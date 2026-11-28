# SADMS AI sales agent

An AI sales assistant ("SADMS Sahayak") that sells SADMS on your website and on WhatsApp, around
the clock, in English, Hindi and Marathi. It answers questions from a fixed knowledge base, works
out prices from the official price list, collects a prospect's details with their consent, records
demo requests, hands over to a person when needed, and e-mails your team every new lead.

It also includes a landing page for SADMS with the chat widget built in, and a password-protected
leads page.

```
Visitor (website widget or WhatsApp)
   -> public/chat.php or public/whatsapp.php      checks, rate limits, signature
   -> SalesAgent  ->  Claude API (claude-opus-5-5) + 4 tools
                         save_lead · calculate_quote · request_demo · handoff_to_human
   -> SQLite or MySQL: conversations, leads, usage  ->  e-mail / webhook alert to your team
```

Built on PHP 8.2 with no framework, like the main SADMS API, so it runs on the same kind of
Hostinger shared hosting. It uses the official Anthropic PHP SDK.

## What's in this folder

| Path | What it is |
| --- | --- |
| `knowledge/*.md` | Everything the agent knows about SADMS. **The agent says only what is written here.** |
| `prompts/system.md` | The agent's rules: role, tone, accuracy, privacy, when to use each tool |
| `pricing.json` | The only price list (used by the agent's quotes and the landing page) |
| `src/` | The agent: Claude client, tool loop, storage, WhatsApp, chat endpoint, leads page |
| `public/` | Web root: `index.php` (landing page), `widget.js`, `chat.php`, `whatsapp.php`, `admin.php`, `privacy.php` |
| `bin/` | `chat.php` (talk to the agent in a terminal), `quote.php`, `export-leads.php`, `purge-conversations.php`, `hash-password.php`, `build-release.sh` |
| `tests/` | 55 offline tests (`php tests/run.php`) and a browser smoke test |

## Try it on your computer

Needs PHP 8.2+ (with pdo_sqlite, curl, mbstring) and Composer.

```bash
cd apps/sales-agent
```

```bash
composer install
```

```bash
cp .env.example .env
```

Preview the website and widget without AI (fixed replies, no API key):

```bash
SALES_AGENT_DEMO_MODE=1 WEBSITE_URL=http://127.0.0.1:8099 php -S 127.0.0.1:8099 -t public
```

Open http://127.0.0.1:8099 and click "Ask our assistant now".

With real AI: put your key in `.env` (`ANTHROPIC_API_KEY=...`, create it at platform.claude.com and
set a monthly spend limit there), set `WEBSITE_URL`, then chat in the terminal:

```bash
php bin/chat.php
```

Try: "price for 12 salesmen and 3 drivers", "do you have a Play Store app?", "मला डेमो हवा आहे",
"Tally ke saath kaam karta hai?". Check that it never promises what `02-not-available.md` rules out.

## Deploy on Hostinger (or any PHP hosting)

Use a separate domain or subdomain from the client's live SADMS (for example `www.yourproduct.in`),
never the client's server.

1. Build the upload on your computer: `bin/build-release.sh` creates `build/sadms-sales-agent.zip`
   (production dependencies, no tests, no secrets).
2. In hPanel, create the website or subdomain and choose **PHP 8.2** or newer.
3. Upload and unzip the folder **outside** `public_html`, e.g. `~/sadms-sales-agent/`.
4. Serve only its `public/` folder: point the subdomain's document root at
   `~/sadms-sales-agent/public`, or copy the files of `public/` into `public_html` and add
   `SetEnv SALES_AGENT_ROOT /home/<user>/sadms-sales-agent` to `public_html/.htaccess`.
5. Create `~/sadms-sales-agent/.env` from `.env.example` and fill it in (the API key, `WEBSITE_URL`,
   your phone, WhatsApp and e-mail, `LEAD_NOTIFY_EMAIL`, `MAIL_FROM` on your domain, `ADMIN_USER`
   and `ADMIN_PASSWORD_HASH` from `php bin/hash-password.php`).
6. Make `storage/` writable by PHP. SQLite works out of the box; to use MySQL instead, create a
   database in hPanel and set `DB_DSN`, `DB_USER`, `DB_PASSWORD`. Tables are created automatically.
7. Turn on HTTPS (free SSL in hPanel). Open the site, ask a question, and check that the alert
   e-mail arrives and the lead shows on `/admin.php`.
8. Add a monthly cron job in hPanel: `php ~/sadms-sales-agent/bin/purge-conversations.php 180`.

To show the widget on another site, add one line before `</body>` and list that site in
`ALLOWED_ORIGINS`:

```html
<script src="https://www.yourproduct.in/widget.js" data-endpoint="https://www.yourproduct.in/chat.php" data-whatsapp="919800000000" data-privacy-url="https://www.yourproduct.in/privacy.php" defer></script>
```

## Connect WhatsApp (optional)

Uses Meta's WhatsApp Business Cloud API directly (no reseller needed).

1. In Meta Business Manager, verify your business, create an app at developers.facebook.com and
   add the **WhatsApp** product. Add your business phone number (it cannot stay on the normal
   WhatsApp app at the same time).
2. Create a permanent access token (a system user with `whatsapp_business_messaging`), and copy the
   **Phone number ID** and the app's **App secret**.
3. Fill `WHATSAPP_ACCESS_TOKEN`, `WHATSAPP_PHONE_NUMBER_ID`, `WHATSAPP_APP_SECRET` and choose any
   long random `WHATSAPP_VERIFY_TOKEN` in `.env`. Check Meta's current Graph API version and set
   `WHATSAPP_GRAPH_VERSION` if it differs from the default.
4. In the app's WhatsApp configuration, set the callback URL to `https://<your-site>/whatsapp.php`,
   the verify token to the same value, and subscribe to **messages**.
5. Send "Hi" to the number from another phone. The agent marks it read, shows "typing…" and replies.

Replies to messages people send you are free or nearly free on WhatsApp's current pricing; messages
you start (follow-ups, broadcasts) need approved templates and are charged per message. This agent
only replies within the 24-hour window that each customer message opens.

## Lead alerts and the leads page

- Every new lead with a mobile number, every demo request and every call-back request e-mails
  `LEAD_NOTIFY_EMAIL`, with a WhatsApp link to the prospect and a link to the conversation.
- `LEAD_WEBHOOK_URL` (optional) receives the same events as JSON: point it at a Google Apps Script
  web app to append rows to a Google Sheet, or at Zapier, Make or a Slack workflow.
- `/admin.php` (after setting `ADMIN_USER` and `ADMIN_PASSWORD_HASH`) lists leads, shows each
  conversation, downloads a CSV, and shows the AI usage for the last 7 days.

## Costs and limits

The default model is Claude Opus 5.5 at low effort ($4 input / $20 output per million tokens). The
large system prompt is cached, so a typical reply costs roughly ₹1.5–3; the first message after a
quiet spell costs a few rupees more while the cache warms up. A full conversation of about 10
messages comes to roughly ₹20–35. Measure your own numbers on `/admin.php` and in the Claude
Console.

Built-in brakes: `DAILY_API_CALL_CAP` (hard stop per day), per-IP and per-WhatsApp-number rate
limits, a cap on messages per conversation, and a 1,000-character message limit. When a limit is
hit, visitors get your phone and WhatsApp details instead.

To spend less, set `SALES_AGENT_MODEL=claude-sonnet-5-5` or `claude-haiku-5-5`, then re-test the
example questions above before keeping it: cheaper models need a closer check on accuracy.

## Keeping the agent truthful

- When SADMS gains a feature (logo on invoices, retailer portal, Android app…), move it from
  `knowledge/02-not-available.md` to `knowledge/01-product.md` the day it ships, not before.
- Change prices only in `pricing.json`; the agent and the landing page both read it.
- Read a few transcripts on `/admin.php` every week. If the agent got something wrong, fix the
  knowledge file or the rule in `prompts/system.md`, not the code.
- Don't put the first client's name, figures or logo anywhere here without their written permission.

## How it works (for developers)

- **Model call:** `src/Claude/AnthropicSdkClient.php` calls `beta.messages.create` with adaptive
  thinking, `output_config.effort` (default `low` for fast chat replies), strict tool schemas, and
  the server-side refusal fallback (`fallbacks: "default"`), so a safety false positive on a normal
  sales question is retried on a fallback model instead of failing.
- **Caching:** the system prompt (rules, company details, price list, knowledge) is identical for
  every visitor on a given day and carries a cache breakpoint; automatic caching covers each growing
  conversation. Dates and channel details are appended as system messages after the visitor's
  message, never written into the cached prompt.
- **History:** each conversation is stored as the exact API history and only ever appended to,
  thinking blocks included, which keeps earlier reasoning valid and the cache warm. If the prompt or
  tools change (new prices, edited knowledge), earlier thinking blocks are dropped once; if the API
  reports a changed history, the same recovery runs once automatically.
- **Tools:** model inputs are validated server-side (`src/Agent/LeadValidator.php`), prices are
  computed in code (`src/Pricing.php`), and all tool results for a turn go back in one message.
- **Messages API, not Managed Agents:** the tools only write to your own database, replies must be
  quick on shared hosting, and there is nothing for a hosted sandbox to do, so the agent loop runs
  here on the Messages API.
- **Safety:** CORS allow-list, rate limits, a daily call cap, Meta signature checks on the webhook,
  replies rendered as text in the widget (never as HTML), formula-safe CSV, escaped admin pages, and
  no API key or chat text in the logs.

## Tests

```bash
php tests/run.php
```

Browser smoke test (needs Node and Playwright):

```bash
SALES_AGENT_DEMO_MODE=1 DB_DSN=sqlite:/tmp/sa-smoke.sqlite WEBSITE_URL=http://127.0.0.1:8099 php -S 127.0.0.1:8099 -t public &
```

```bash
node tests/browser/widget-smoke.mjs
```

The unit tests use a scripted fake of the Claude API, plus the real SDK over a mocked network, so
they run offline and cost nothing. They do not replace a first test against the live API with your
own key (see "Try it on your computer").

## Use it from Claude Code

`.claude/agents/sadms-sales-agent.md` at the repository root defines a `sadms-sales-agent` helper
for your own team: ask Claude Code to "use the sadms-sales-agent to draft a Marathi WhatsApp message
for a cattle-feed distributor in Sangli with 8 salesmen", or to prepare a quote, a demo plan or an
answer to an objection. It reads the same knowledge files and price list as the website agent.
