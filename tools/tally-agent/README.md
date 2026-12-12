# SADMS Tally Agent

Puts SADMS sales invoices, credit notes, receipts and refunds into TallyPrime automatically — no manual entry.

It runs on the office PC where TallyPrime is open. Every minute it asks SADMS (over the internet, with its own token)
whether anything new needs to go to Tally, posts it to TallyPrime on the same PC, and tells SADMS what TallyPrime said.
SADMS decides what is sent and prepares every entry; the agent only carries it. Everything it does is visible on the
**Tally Sync** screen in SADMS (Super Admin).

It comes as one zip, `SADMS-Tally-Agent-<version>-win-x64.zip`, with everything it needs inside — including Node.js
(the program that runs it), in its `node` folder. Nothing gets installed on the PC.

## What you need

- The PC where TallyPrime is used — 64-bit Windows 10 or 11 — with internet access.
- The zip, from the SADMS developer.
- TallyPrime with the company open, and its XML port switched on (step 2).

## Set up (about 15 minutes)

1. **Unzip it.** Right-click the zip > **Properties**; if there is an **Unblock** box at the bottom, tick it and click
   **OK** (otherwise Windows asks "Do you want to run this file?" every time the agent starts). Then right-click the zip
   > **Extract All…**, type `C:\` as the destination and click **Extract**. You now have `C:\SADMS-Tally-Agent`. Keep it
   there, not under *Program Files*: the agent writes its log in its own folder.

2. **Switch on TallyPrime's XML port.** In TallyPrime press **F1 (Help) > Settings > Connectivity > Client/Server
   configuration** and set *TallyPrime acts as* to **Both** (or Server), *Port* **9000**. Accept, and keep the company
   open.

3. **Create the agent's token.** In SADMS open **Tally Sync**, fill in the settings (the Tally company name exactly as
   TallyPrime shows it, the first invoice date to send, and your ledger names), then in *Agent on the Tally PC* click
   **Create agent token**. SADMS shows a ready `config.json` **once** — copy it and save it as `config.json` in the
   agent folder (next to `agent.mjs`; in Notepad choose *Save as type: All files*, or it becomes `config.json.txt`).
   Keep this file private: anyone with the token can collect your invoices' accounting entries. If it is ever exposed,
   revoke it on the same screen and create a new one.

4. **Check the setup.** Double-click **`check-setup.cmd`**. It checks the config, that TallyPrime answers, which
   companies are open, and that SADMS accepts the token. It sends nothing to Tally. Fix anything marked FAIL.

5. **Test in a scratch company first.** See *Before going live* in `docs/TALLY_SYNC.md` in the SADMS repository (the
   developer has it; the checklist takes the CA about 30 minutes).

6. **Start it.** Double-click **`install-autostart.cmd`**. The agent starts now, without a window, and every time you
   sign in to Windows. (To run it in a visible window instead, use `start-agent.cmd`; close the window to stop it.)

## Day to day

Nothing to do. Keep TallyPrime open with the company loaded during the day; the agent catches up by itself whenever
TallyPrime was closed or the internet was down. Check the **Tally Sync** screen now and then: anything TallyPrime
refused is listed under *Need attention* with TallyPrime's own message (usually a ledger name that does not exist in
Tally). Fix it in Tally or in the settings, then click **Retry**.

## Installing a new version

Double-click `uninstall-autostart.cmd` (stops the agent), extract the new zip to `C:\` again and choose **Replace the
files in the destination**, then double-click `install-autostart.cmd`. Your `config.json`, log and state are not in the
zip, so they stay as they are.

## Files

| File | What it is |
|---|---|
| `agent.mjs`, `lib/` | The agent (plain JavaScript) |
| `node/` | Node.js, which runs the agent: the official Windows build (publisher "OpenJS Foundation"), used only by this folder |
| `config.json` | Your settings and token — create it from `config.example.json` or from the Tally Sync screen. Never share it |
| `check-setup.cmd` | Tests the setup; sends nothing |
| `start-agent.cmd` | Runs the agent in a window |
| `install-autostart.cmd` / `uninstall-autostart.cmd` | Start with Windows (no admin rights needed) / stop and remove |
| `logs/agent-YYYY-MM-DD.log` | What happened each day (kept 14 days). The token is never written to it |
| `state/` | Answers not yet reported to SADMS (internet was down) and the "already running" lock |
| `BUILD-INFO.txt`, `SHA256SUMS.txt` | Which version this is and how it was built; the SHA-256 of every file in the zip |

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
| `Cannot read …config.json` | `config.json` is missing, or Notepad saved it as `config.json.txt` — see step 3 |
| `Cannot start Node.js` | The `node` folder is missing: extract the whole zip again (step 1). The agent needs 64-bit Windows 10 or 11 |
| Windows asks "Do you want to run this file?" each time | The zip was not unblocked: do step 1 again, ticking **Unblock** before extracting |

## For the developer

`npm test` runs the agent's tests (mock TallyPrime and mock SADMS) and the packaging tests. The backend side and its
tests are in `apps/api-php` (`TallySync*`, `TallyDocuments`, `test_tally_sync*.php`); the design is in
`docs/TALLY_SYNC.md`. From this folder the agent also runs with any installed Node.js 18 or newer — the launchers use
`node\node.exe` when it is there, and the `node` on the PATH otherwise.

**Building the office package.** Commit your changes, then run `npm run package`. It writes
`dist/SADMS-Tally-Agent-<version>-win-x64.zip` and a `.sha256` file next to it. The zip holds the agent's files (an
explicit list: never `config.json`, `logs`, `state` or tests), the launchers with CRLF line ends, `node\node.exe` and
Node.js's `LICENSE`, `BUILD-INFO.txt` and `SHA256SUMS.txt`. Node.js is downloaded once into `packaging/cache/` and must
match `packaging/node-runtime.json` byte for byte (SHA-256), or nothing is built; `--runtime-zip <file>` uses a copy you
already have. File times and the recorded source come from the last commit that changed anything packaged, so a rebuild
of the same source gives the same files. `npm run verify-package -- <zip>` checks any package against its own
`SHA256SUMS.txt` and prints its `BUILD-INFO.txt`.

**Updating the bundled Node.js** (do it for Node.js security releases): pick the newest LTS from
<https://nodejs.org/dist/index.json>; download its `SHASUMS256.txt`, `SHASUMS256.txt.sig` and `node-vX.Y.Z-win-x64.zip`;
check the signature (`gpg --verify SHASUMS256.txt.sig SHASUMS256.txt`, with the keys from
<https://github.com/nodejs/release-keys>) and the zip's line in `SHASUMS256.txt`; then put the new version, URL, size and
SHA-256 values (zip, `node.exe`, `LICENSE`) in `packaging/node-runtime.json`, with what you checked under `verified`.
Run `npm test` and `apps/api-php/test_tally_sync_agent_e2e.php` with that Node.js, raise the agent version in
`package.json` and `lib/cycle.mjs`, and build.
