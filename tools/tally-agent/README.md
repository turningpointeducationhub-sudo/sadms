# SADMS Tally Agent

Puts SADMS sales invoices, credit notes, receipts and refunds into TallyPrime automatically — no manual entry.

It runs on the office PC where TallyPrime is open. Every minute it asks SADMS (over the internet, with its own token)
whether anything new needs to go to Tally, posts it to TallyPrime on the same PC, and tells SADMS what TallyPrime said.
SADMS decides what is sent and prepares every entry; the agent only carries it. Everything it does is visible on the
**Tally Sync** screen in SADMS (Super Admin).

## What you need

- The PC where TallyPrime is used, with internet access.
- **Node.js LTS** (version 18 or newer) — free installer from <https://nodejs.org>. Accept the defaults.
- TallyPrime with the company open, and its XML port switched on (step 2).

## Set up (about 15 minutes)

1. **Copy this folder** (`sadms-tally-agent` from `SADMS-Tally-Agent-1.0.0.zip`, or `tools/tally-agent` in the
   repository) to the Tally PC, for example `C:\SADMS-Tally-Agent`.

2. **Switch on TallyPrime's XML port.** In TallyPrime press **F1 (Help) > Settings > Connectivity > Client/Server
   configuration** and set *TallyPrime acts as* to **Both** (or Server), *Port* **9000**. Accept, and keep the company
   open.

3. **Create the agent's token.** In SADMS open **Tally Sync**, fill in the settings (the Tally company name exactly as
   TallyPrime shows it, the first invoice date to send, and your ledger names), then in *Agent on the Tally PC* click
   **Create agent token**. SADMS shows a ready `config.json` **once** — copy it and save it as `config.json` in the
   agent folder (next to `agent.mjs`). Keep this file private: anyone with the token can collect your invoices'
   accounting entries. If it is ever exposed, revoke it on the same screen and create a new one.

4. **Check the setup.** Double-click **`check-setup.cmd`**. It checks the config, that TallyPrime answers, which
   companies are open, and that SADMS accepts the token. It sends nothing to Tally. Fix anything marked FAIL.

5. **Test in a scratch company first.** See *Before going live* in `docs/TALLY_SYNC.md` (the checklist takes the CA
   about 30 minutes). That test uses the downloadable test files, not this agent: never turn sync on while the
   company name in SADMS points at a scratch company — whatever the agent posts there is never sent again.

6. **Start it.** Double-click **`install-autostart.cmd`**. The agent starts now, without a window, and every time you
   sign in to Windows. (To run it in a visible window instead, use `start-agent.cmd`; close the window to stop it.)

## Day to day

Nothing to do. Keep TallyPrime open with the company loaded during the day; the agent catches up by itself whenever
TallyPrime was closed or the internet was down. Check the **Tally Sync** screen now and then: anything TallyPrime
refused is listed under *Need attention* with TallyPrime's own message (usually a ledger name that does not exist in
Tally). Fix it in Tally or in the settings, then click **Retry**.

## Files

| File | What it is |
|---|---|
| `agent.mjs`, `lib/` | The agent (plain JavaScript, no other software needed besides Node.js) |
| `config.json` | Your settings and token — create it from `config.example.json` or from the Tally Sync screen. Never share it |
| `check-setup.cmd` | Tests the setup; sends nothing |
| `start-agent.cmd` | Runs the agent in a window |
| `install-autostart.cmd` / `uninstall-autostart.cmd` | Start with Windows (no admin rights needed) / stop and remove |
| `logs/agent-YYYY-MM-DD.log` | What happened each day (kept 14 days). The token is never written to it |
| `state/` | Answers not yet reported to SADMS (internet was down) and the "already running" lock |

`config.json` options: `sadmsUrl` (default `https://sadms.shop/api/v1`), `agentToken`, `tallyUrl` (default
`http://localhost:9000`; use `http://<tally-pc>:9000` to run the agent on another PC in the office), `tallyEncoding`
(`utf-8`; set `utf-16le` only if Marathi/Hindi names arrive in Tally as `?` or boxes), `batchSize` (10),
`tallyTimeoutSeconds` (60), `logDir` (`logs`), `logRetentionDays` (14).

## Troubleshooting

| Message | What to do |
|---|---|
| `TallyPrime is not running or not listening at http://localhost:9000` | Open TallyPrime; check step 2 (port 9000, acts as Both/Server) |
| `The Tally company "…" is not open in TallyPrime` | Open that company in TallyPrime, or correct the company name in SADMS > Tally Sync > Settings |
| `SADMS refused the agent token` | The token was revoked or mistyped: create a new one on the Tally Sync screen and replace `config.json` |
| `Cannot reach SADMS` | Internet is down; the agent retries by itself |
| `Ledger 'X' does not exist!` on the Tally Sync screen | Create ledger X in Tally, or change the ledger name in the settings to the one Tally uses; then Retry |
| `Another SADMS Tally Agent is already running` | It is already running in the background — nothing to do |
| Marathi/Hindi names show as `?` in Tally | Set `"tallyEncoding": "utf-16le"` in `config.json` and restart the agent |

## For the developer

In the repository, `npm test` in `tools/tally-agent` runs the agent's tests (mock TallyPrime and mock SADMS; they are
not included in the zip). The backend side and its tests are in
`apps/api-php` (`TallySync*`, `TallyDocuments`, `test_tally_sync*.php`); the design is in `docs/TALLY_SYNC.md`.
