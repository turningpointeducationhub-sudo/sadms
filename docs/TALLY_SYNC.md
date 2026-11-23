# Tally sync agent

**Status: local build, tested here, not deployed. Not yet run against a real TallyPrime** — only against a strict
simulator (see *Verification*). The first run must be in a scratch Tally company (*Before going live*).

SADMS posts its accounting documents into the CA's TallyPrime company automatically, replacing manual entry and the
Excel hand-over. The CA / Tally Excel export stays as it is (see *Living with the CA export*).

## How it works

```
 SADMS (sadms.shop)                         office PC
 ┌─────────────────────────┐   HTTPS    ┌──────────────────────┐  HTTP   ┌────────────┐
 │ planner → sync queue    │◄──────────►│ tools/tally-agent    │◄───────►│ TallyPrime │
 │ builds every Tally XML  │  agent     │ (Node.js, no deps)   │ :9000   │  company   │
 │ reads every Tally answer│  token     └──────────────────────┘         └────────────┘
 └─────────────────────────┘
```

TallyPrime only listens on the office PC, so SADMS cannot reach it; the agent there reaches out instead (outbound
HTTPS works through any office router). **SADMS decides and builds; the agent carries.** All accounting logic is PHP in
this repository, tested and deployed by the normal release process; the agent rarely needs updating.

Each poll (every 60 s, immediately again while there is work): the agent checks TallyPrime (`GET :9000` banner, and a
read-only export of the open companies), sends a heartbeat, SADMS plans new work and hands out up to 10 ready jobs with
their exact XML; the agent posts each to TallyPrime and reports TallyPrime's raw answer at once; SADMS reads the answer
(`TallyXml::classify`) and marks the job **In Tally**, **Needs attention** (TallyPrime refused it, with its message) or
back to **Waiting** (TallyPrime closed, or the company not open — retried with back-off).

| Piece | Where |
|---|---|
| Schema (3 new tables, additive) | `apps/api-php/database/migrations/2026_11_21_tally_sync.sql` |
| Settings (JSON in `settings`, key `tally.sync`) | `src/Domain/TallySyncSettings.php` |
| What to send — discovery from source tables | `src/Domain/TallySyncPlanner.php` |
| The XML — masters and vouchers | `src/Domain/TallyDocuments.php`, `TallyEntries.php`, `TallyXml.php` |
| Hand-out, answers, admin actions | `src/Domain/TallySyncQueue.php` |
| Agent token | `src/Domain/TallyAgentTokens.php` |
| HTTP | `src/Http/Controllers/TallyAgentController.php` (agent), `TallySyncController.php` (admin), `src/routes.php` |
| Screen | `apps/web/src/pages/TallySyncPage.tsx` (`/tally-sync`, Super Admin) |
| Agent | `tools/tally-agent/` (README there is the setup guide for the office) |

**No existing write path changed.** The planner reads invoices, credit notes, payments and refunds directly, so
dispatch, payments, the driver portal, credit notes and refunds are untouched, and nothing that creates a document can
"forget" to queue it. The sync writes only its own tables.

## What is sent

From the **start date** in the settings (India business date; e.g. start 1 Nov includes an invoice issued at 00:00 IST
on 1 Nov, not one at 23:30 IST on 31 Oct). The start date also governs what is already waiting: moved later, waiting
items dated before it are not sent (shown as "Not sent", reason "Dated before the start date"); moved back, they are queued
again with their own numbers. Items already handed to the agent are never affected (they may be in Tally already).

| SADMS | Tally voucher | Ledger lines (debit −, credit +) |
|---|---|---|
| Invoice (issued at dispatch) | **Sales**, number = SADMS invoice number, `REMOTEID=SADMS-INV-<id>` | party −total (bill **New Ref** = invoice no.); per line: stock item, qty, net rate, taxable +, allocated to the sales ledger; CGST/SGST or IGST +, cess +, round-off ± |
| Issued credit note | **Credit Note**, its own number, reference = original invoice no./date | party +total (**Agst Ref** invoice); goods back −taxable; taxes − |
| Payment (cash, UPI, cheque, bank transfer) | **Receipt**, `SADMS/R/00001`… | party +amount (**Agst Ref** invoice, or **On Account** if that invoice was not sent by the agent); cash/bank − |
| Refund | **Payment**, `SADMS/P/00001`… | party −amount; cash/bank + |
| Order cancelled after its invoice was sent; payment reversed; refund corrected; credit note cancelled | **Cancel** of the voucher already sent (found by type, number and date) | — |

Values are the frozen ones, exactly as on the PDF and the CA export: invoice header and `order_items` as issued, buyer
name/GSTIN/address and date from the issue-time snapshot (legacy invoices: current retailer record). Nothing is
recalculated. A document whose lines no longer add up to its header is **blocked** in SADMS with the reason and never
sent. Every voucher is proved to balance to the paisa before it leaves SADMS.

**Not sent, by rule (shown as "Not sent" with the reason):** invoices whose order was cancelled before they were handed
to the agent (as the CA export does); invoices already in a CA Excel batch when the sync comes to queue them (setting, on
by default — "Send anyway" per invoice if the CA never imported that file); waiting items dated before the start date;
payments reversed, refunds corrected or credit notes cancelled before they were handed to the agent; method `CREDIT` (a
payment term, not money received). An item that *was* handed to the agent is never skipped this way — see *Check in
Tally* below.

**Masters, created only if missing** (`ACTION="Create"` + `@@DUPIGNORE`; an existing Tally master is never changed):
party ledgers (group from settings, bill-wise on, address, state, PIN, GSTIN, PAN), stock items (base unit, HSN, GST
rate) and units for item invoices, and the configured sales / tax / round-off / cash / bank ledgers. A party's Tally
name is fixed when first queued; a second retailer with the same shop name becomes `NAME (code)` so accounts never
merge. On the screen, a party or item can be pointed at a name the CA already uses. With *create masters* off, all of
them must already exist in Tally.

**Order is enforced:** units → ledgers / parties → stock items → invoices → credit notes, receipts and refunds against
those invoices → cancellations. A job waits while something it needs is waiting or refused; the screen shows what.

**No duplicates.** Each voucher carries a stable `REMOTEID`; TallyPrime keys the voucher by it, so if an answer is lost
and the same voucher is sent again, TallyPrime updates the copy it has (`ALTERED`) instead of adding a second one.
Hand-outs expire after 15 minutes if the agent never answers; a late answer still counts. *This TallyPrime behaviour is
the one assumption the checklist below verifies on the real product (item 9).*

**Check in Tally — cancelled in SADMS after it was handed to the agent.** A voucher whose answer never came back (the
hand-out expired, or the connection broke after TallyPrime may have taken it) goes back to *Waiting* and may already be
in Tally. If its document is then cancelled, reversed or corrected in SADMS before it is sent again, SADMS does not know
whether Tally has it, and it plans a cancellation only for what is known to be in Tally. So such an item is **never
skipped**: it goes to **Needs attention** with code `CHECK_IN_TALLY` and names the voucher to look for, e.g. *"The order
was cancelled in SADMS after this invoice was handed to the agent, so it may already be in Tally. Check whether Sales
voucher INV-21 dated 11 Nov 2026 is in Tally; if it is, cancel it there. Then mark this item as handled outside the
agent (Skip)."* Look the voucher up in Tally, cancel it there if it is there, then click **Skip** with a reason. (Retry
cannot send it — its document is cancelled — so it comes straight back.)

- The rule is "handed to the agent at least once", whether the item is waiting or was refused: a re-send can be refused
  (e.g. a ledger renamed in Tally) after an earlier copy did reach Tally. An item refused on its only hand-out and then
  cancelled therefore also asks for the check, though TallyPrime said no — it was in *Needs attention* already.
- An item never handed to the agent is *Not sent*, exactly as before.
- A late answer still settles it: the agent keeps answers it could not report and sends them first when it is back
  online. If TallyPrime did create the voucher, the item becomes *In Tally* and the agent then cancels it there like any
  other cancelled document; any other answer leaves it for the check.
- Why not cancel it in Tally automatically? A cancel for a voucher Tally may not have only works if SADMS reads
  TallyPrime's "voucher not found" answer as success, and that answer has never been seen from a real TallyPrime. Read
  wrongly, it would leave the extra voucher in the CA's books while SADMS says it is not there — the very failure this
  rule prevents. The case is rare (a lost answer, then a cancellation within minutes), so a person checks.

## Settings (Tally Sync screen)

Tally company name (exact), start date, item or accounting invoices, switches for receipts / credit notes / refunds /
creating masters / HSN & GST on items / skipping CA-exported invoices, voucher type names, party and stock groups, and
ledger names: sales (may contain `{rate}`, e.g. `Sales @ {rate}%`, for one ledger per GST rate), sales return, CGST,
SGST, IGST, cess, round-off, cash, bank, and optional UPI / cheque / bank-transfer ledgers. Changing ledger names takes
effect for every voucher not yet sent (new ledgers are created first).

## Tally company prerequisites

- GST enabled; *Maintain inventory* on for item invoices.
- **Sales and Credit Note voucher types keep SADMS's numbers**: *Method of voucher numbering* = *Manual* or
  *Automatic (Manual Override)*; *Prevent duplicates* = Yes is recommended. The invoice number in Tally must be the one
  on the customer's PDF (GST).
- Voucher types named in the settings exist (defaults: Sales, Credit Note, Receipt, Payment).
- Company open in TallyPrime on the agent's PC; TallyPrime XML port on (agent README, step 2).

## Before going live — scratch-company checklist (for the CA)

Do this once in a **copy** of the company (or a new test company with the same ledger names), never the live one.
Use the **test files**, not the agent:

1. On the Tally Sync screen, with sync **off**, set the Tally company name to the scratch company's name, the start
   date and the ledger names, save, and click **Check for new documents** (this only queues; nothing is sent).
2. Download the two test files (*Parties, items & ledgers* and *Vouchers*) and import them by hand in the scratch
   company: *Import > Masters* for the first file, then *Import > Transactions* for the second. Downloading changes
   nothing in SADMS.

**Never turn sync on while the company name points at a scratch company.** Everything the agent posts is marked as in
Tally and is never sent again, so it would never reach the real company. To try the agent itself end to end against a
scratch company, use a separate test installation of SADMS, not production.

| # | Check | Expected |
|---|---|---|
| 1 | Masters import | Parties under the chosen group with GSTIN, state and address; stock items with unit, HSN and GST rate; ledgers that already existed left exactly as they were |
| 2 | One voucher per invoice | One Sales voucher per SADMS invoice, numbered with the SADMS invoice number, dated with the PDF date |
| 3 | Party and GST details on the voucher | Buyer name, GSTIN, state and place of supply as on the PDF; intra-state CGST+SGST, inter-state IGST |
| 4 | Items | Stock items matched (Marathi/Hindi names readable, not `?`), quantities and units as invoiced |
| 5 | Amounts kept as sent | Taxable values, tax amounts and invoice totals equal the PDF to the paisa (Tally must not recompute them) |
| 6 | Round-off | Only on older invoices that had one, posted once to the round-off ledger |
| 7 | Receipts / credit notes / refunds | Receipts reduce the right invoice's bill (or go On Account where stated); credit note references the original invoice |
| 8 | GSTR-1 view in Tally | The invoices appear with the right taxable value and tax; note any "uncertain" items for the CA to classify |
| 9 | **Import the vouchers file a second time** | TallyPrime reports them as *Altered* (or ignored) and the Day Book shows **no duplicates** |
| 10 | Errors | The import log shows no rejected vouchers; if any, note the voucher number and TallyPrime's exact message |

Report **Pass / Fail** with screenshots of anything that failed. Go live only after a pass: set the **real** company
name, set the start date to the day after the last invoice the CA already has in Tally, install the agent on the Tally
PC (`check-setup.cmd` must pass), then turn sync on. Items queued during the test that are dated before the new start
date are skipped automatically ("Not sent: dated before the start date"); the rest are sent to the real company, each built at
the moment it is sent, with the settings of that moment. Look at the work list before turning sync on.

## Living with the CA export

The two channels guard against each other, so an invoice does not reach Tally twice:

- **Agent side:** an invoice that is already in a CA Excel batch when the sync comes to queue it is not sent (setting,
  on by default; "Send anyway" per invoice if the CA never imported that file). An invoice queued *before* it went into
  a batch is still sent — the CA export warns about exactly those (next point).
- **CA export side:** the preview lists every invoice in the selection that the agent has already posted into Tally,
  or has queued to post (waiting, being sent, or refused and waiting for a retry), and generating a file that contains
  them needs its own explicit acknowledgement — never silently allowed, never blocked, exactly like the existing
  warning about earlier batches. The batch history and the audit log record how many there were. If the CA should
  enter a queued invoice from the Excel instead, mark it *Skip* on the Tally Sync screen first.

Once the agent is live for a date range, **stop sending CA Excel files for the same dates.**

## Deploy (when authorised)

The step-by-step procedure, server scripts, checks and rollback are in the release package:
`.release-audit/release-packages/TALLY_SYNC_AGENT_2026-11-21/README.md` (build the deployable archive with
`build_package.sh` in that folder). In short — same discipline as every release (`docs/DEPLOYMENT.md`): backup first;
**migration before code**; backend, then frontend; the agent last, on the office PC.

1. Apply `2026_11_21_tally_sync.sql` (additive, re-runnable) and record it in the ledger.
2. Backend: new files `src/Domain/Tally{Blocked,Documents,Entries,Xml,SyncSettings,SyncPlanner,SyncQueue,AgentTokens}.php`,
   `src/Http/Controllers/Tally{Agent,Sync}Controller.php`, and the read-only `scripts/tally_sync_deploy_check.php`; changed `src/routes.php` (+14 routes, nothing else — verified
   by diffing the registered route tables: 208 existing routes identical, same order, roles and capabilities);
   changed `src/Domain/CaSalesExportService.php` and `src/Http/Controllers/CaSalesExportController.php` (the CA export's
   agent warning; no column or profile change — `ca-sales-v2` stays). Check their live baselines first: both were
   deployed in the CA / Tally export release.
3. Frontend build with `/tally-sync` and the CA export page's agent warning (`CaTallyExportPage.tsx`).
4. Read-only checks: `POST /api/v1/tally-agent/poll` without a token → 401 `AGENT_TOKEN_INVALID`; `/tally-sync/status`
   anonymous → 401, non-admin → 403.
5. Sync is **off** until an admin fills in the settings and turns it on — deploying sends nothing.

**Rollback:** turn sync off or revoke the token on the screen (immediate, no deploy). A code rollback needs no schema
change (old code ignores the tables). **Never drop `tally_sync_jobs`**: its synced rows are the record of what is in
Tally (with the exact XML and answer); without it a re-release would post everything again.

## Security

- The agent token reaches only `POST /tally-agent/poll` and `/tally-agent/results`, only its tenant's queue, and never
  any user route (those require a JWT). Stored as SHA-256; shown once; revocable; at most 5 active per company.
- The agent sends only a heartbeat and TallyPrime's answers. It never writes SADMS business data.
- The settings screen and every admin route are Super Admin only (route table and controller).
- Tokens must travel over HTTPS (the agent refuses a plain-http SADMS URL except for localhost testing) and are never
  written to the agent's log.

## Known limits

- **Not yet run against a real TallyPrime** — the XML follows TallyPrime's documented Import Data format, but only a
  simulator has received it. Run the checklist first.
- Masters are create-only: later edits to a retailer or product in SADMS are not pushed to an existing Tally master
  (each invoice still carries its own issue-time buyer details).
- Not synced: purchases, stock adjustments, opening balances (SADMS has no purchase side); delivery challans and
  purchase orders (not accounting documents).
- Item rate sent is the net rate (taxable ÷ quantity); the exact taxable amount is what Tally keeps.
- An invoice cancelled before it reached Tally is not sent at all (no cancelled placeholder in Tally), as in the CA export.
- A document cancelled in SADMS after its voucher was handed to the agent, while TallyPrime's answer is missing, needs a
  person to check Tally (*Check in Tally*): the one case where SADMS cannot know what Tally has.
- One Tally company per SADMS company. The agent runs while the Tally PC is on and someone is signed in — which is
  also when TallyPrime itself runs.

## Verification (local, 2026-11-22; *Check in Tally* 2026-11-23)

- `test_tally_sync.php` — 49 checks against a strict simulated TallyPrime that parses each request, refuses unknown
  ledgers/items/units and unbalanced vouchers, keys vouchers by REMOTEID and cancels by number/date. Negative controls:
  dropping the round-off line blocks the affected invoice and fails 9 checks; breaking any one part of the start-date
  rule (not applied, the handed-out guard, the "Send anyway" exemption, the CA re-check when the date moves back) fails
  at least one.
- *Check in Tally* (3 of the 49): a lost answer (hand-out expired; TallyPrime has the voucher) then the order cancelled;
  a receipt whose connection broke after TallyPrime took it, and one whose re-send was refused after a lost answer, then
  reversed; a late answer arriving afterwards. Negative controls, each run against this test file: the code before the
  rule fails all 3 (the invoice comes out *Not sent*, error code empty, although TallyPrime has it); applying it only to
  waiting items, not refused ones, fails 2 (the refused re-send is skipped); leaving the old skip rule for refused items
  fails 3 (it skips the item just marked); ignoring the late answer fails 2; treating never-handed-out items the same
  fails 3 (including the existing "reversed before it was sent" check).
- `test_tally_sync_agent_e2e.php` — 6 checks: the real `public_html/index.php`, the real agent under Node.js and the
  simulator over HTTP: `--check`, a full sync, heartbeat, log hygiene, a cancellation after sync, token revocation.
- Agent: 11 `node:test` cases (`tools/tally-agent`, `npm test`).
- Frontend: 21 new tests (17 Tally Sync screen, 4 CA export warning — including a generate refused because the agent
  posted an invoice after the preview loaded, which refreshes the preview so the warning appears; negative control
  confirmed); full suite 84 files / 924 tests; `tsc` clean; production build OK.
- `test_ca_sales_export.php`: the original 42 checks pass unchanged, with and without the agent's tables; 4 new checks
  (agent invoices listed — posted or queued, never skipped, cancelled-in-Tally or another tenant's; a separate
  acknowledgement, recorded with the batch and audit log; the same over real HTTP; unchanged behaviour once the agent
  tables are dropped). Negative control: removing the acknowledgement guard fails 2 of them.
- The other existing backend suites need the pre-provisioned throwaway databases (not available in this environment);
  `routes.php` was verified separately as above.
