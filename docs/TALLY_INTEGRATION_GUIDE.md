# SADMS ↔ Tally Integration: Research, Scenarios and Step-by-Step Implementation Guide

> Status: planning guide (2026-11-14). Nothing here is built yet except the CA / Tally **Excel** export,
> which is live in production (see `.release-audit/release-packages/CA_TALLY_EXPORT_RELEASE_2026-10-05/`).
> The CA's test import of that Excel file is still pending. **That is step 1 of this guide.**

---

## 0. Summary

1. **The main constraint.** SADMS runs on Hostinger shared hosting. Tally runs on a Windows PC in the
   client's office, behind their router. The SADMS server **cannot open a connection to Tally**. Every live
   integration therefore needs a small program on the Tally PC (the **"Tally Bridge Agent"**). It connects
   *out* to SADMS over HTTPS, fetches pending entries, and posts them to Tally on `localhost:9000`.
2. **Build it in three levels and stop at the one the client needs:**
   - **Level 1: Excel import.** Already built. The CA imports a monthly or weekly file. No network setup.
   - **Level 2: Tally XML file.** Tally imports it natively (Gateway → Import). It brings in masters and
     vouchers exactly, including bill-wise references, receipts and credit notes. No agent needed.
   - **Level 3: Live sync through the bridge agent.** Automatic and near real-time, with retries and an
     error queue in SADMS.
3. **SADMS stays the source of truth** for invoices, credit notes and payments. Tally is the book of
   accounts. Sync runs **one way, SADMS → Tally**. The only exception is an optional read-back of outstanding
   balances. Never let both systems create the same invoice.
4. **Settle these business decisions with the CA before writing code:** ledger names, whether stock is kept
   in Tally, who generates e-invoice IRNs, voucher numbering, and what happens after GSTR-1 is filed (§6).

---

## 1. What SADMS already has (reuse it)

| Asset | Where | Why it matters for Tally |
|---|---|---|
| Invoice issue snapshot (buyer name, GSTIN, address, IST business date frozen at issue) | `apps/api-php/src/Domain/InvoiceIssueSnapshot.php`, table `invoice_issue_snapshots` | Tally must receive the buyer **as invoiced**, not as the retailer looks today. Already solved. |
| Seller snapshot | `DocumentSellerSnapshot.php` | Seller GSTIN / state decides intra- vs inter-state. |
| Per-line tax already computed and stored (`taxable_amount`, `cgst/sgst/igst_amount`, `round_off`) | `order_items`, `invoices` | Send these **exact** values to Tally. Never recompute them in Tally or in the agent. |
| CA export service: reads invoices for a date range, validates, flags legacy rows | `CaSalesExportService.php`, `CaSalesExportProfile.php` | The row-building and validation logic can feed the XML builder too. |
| Export batches with exact file bytes, overlap warning, "CA confirmed imported" status | `ca_export_batches`, `ca_export_batch_invoices` | The same pattern (record what was sent, never regenerate) carries over to XML and live sync. |
| Credit notes (idempotent), payments + reversals, refunds + corrections, driver collections (cash/UPI/cheque) | `CreditNoteService`, `PaymentService`, `RefundService`, `DeliveryCollectionService` | These become Tally Credit Note, Receipt and Payment vouchers. |
| Godowns, stock movements | `godowns`, `Stock.php` | Needed only if the client keeps inventory in Tally. |
| Routes `/api/v1/ca-export/sales/*` (SUPER_ADMIN) | `apps/api-php/src/routes.php:416-421` | New `/tally/*` routes sit beside them. |

---

## 2. Research: every way to get data into Tally

| # | Method | How it works | Good for | Limits |
|---|---|---|---|---|
| A | **Excel import** (built into TallyPrime from Release 4.0) | Gateway → Import → Masters/Transactions → Excel, using a mapping template | Quick start, CA-controlled, no IT setup | Manual. Mapping templates are fragile. Bill-wise allocation, receipts against invoices and credit notes against invoices are hard to express. **SADMS already produces this file.** |
| B | **Tally XML file import** | SADMS generates an `.xml` in Tally's own import format; Import → Masters / Transactions → choose file | Exact vouchers with ledgers, inventory, GST, bill-wise refs, receipts, credit notes. Works offline. | Still a manual import step. Someone must open Tally and import. |
| C | **XML over HTTP (port 9000)**, the standard live method | Tally runs an HTTP server (F1 Help → Settings → Connectivity → "TallyPrime acts as: Server/Both", port 9000). A program POSTs the same XML; Tally replies with created/altered/error counts. | Fully automatic sync and reading data back (ledgers, outstandings, voucher existence) | Tally must be **running, licensed, with the right company open**. Reachable only on the office LAN, so it **needs the bridge agent**. |
| D | **JSON over HTTP** (newer TallyPrime releases) | Same server, JSON payloads instead of XML | Same as C | Depends on the client's Tally release. XML is the most widely supported and documented, so **use XML** unless every client is on a recent release. |
| E | **ODBC** | Tally exposes tables over ODBC on the same port | Reporting and reading | Practically read-only. Not for creating vouchers. |
| F | **TDL customisation** (Tally Definition Language) | A TDL file loaded in Tally adds a "Fetch from SADMS" button that calls the SADMS API from inside Tally | No separate agent program | Needs TDL skills. Must be loaded on every Tally install. Harder to debug and version. Possible later, but not the first choice. |
| G | **Third-party connectors** (commercial middleware) | Paid product sits between an app and Tally | No build effort | Recurring cost. Still needs custom mapping for SADMS. Your data passes through a third party. |
| H | **Tally on cloud / remote desktop** (Tally hosted on a VM) | Tally runs on a server with a fixed address | Lets SADMS reach Tally directly | Exposing port 9000 to the internet is **unsafe**: it has no authentication. Only acceptable over a VPN. The agent model is still simpler. |

**Recommendation for SADMS:** A (finish it) → B → C via the bridge agent. Skip E, F, G and H unless a
specific client forces one.

### Facts about Tally that affect the design
- **Tally has no API keys.** Anyone who can reach port 9000 can write to the books. Keep it on
  `localhost`/LAN only, so the agent should run **on the same PC** and talk to `http://127.0.0.1:9000`.
- **The company must be open (loaded)** in Tally. Target it explicitly with `<SVCURRENTCOMPANY>` in every
  request. Many offices keep one company per financial year ("ABC Distributors 2026-27").
- **Educational (unlicensed) mode only accepts dates on the 1st, 2nd and 31st of a month.** Use a licensed
  test install, or test only with those dates. Otherwise imports fail for reasons that look mysterious.
- **Masters before vouchers.** A sales voucher fails if the party ledger, stock item, unit, sales ledger or
  tax ledger does not exist. The agent must create or alter masters first, in the same push.
- **Sign convention in Tally XML:** debit entries have `ISDEEMEDPOSITIVE=Yes` and a **negative** amount;
  credit entries have `No` and a **positive** amount. All entries in a voucher must sum to exactly 0.00.
- **Response format.** Tally answers every import with
  `<CREATED>`, `<ALTERED>`, `<ERRORS>`, `<LASTVCHID>`, and `<LINEERROR>` text on failure. Parse it and never
  assume success from HTTP 200 alone. Tally returns 200 even when it rejected the voucher.
- **`REMOTEID`** on a voucher or master lets an external system identify its own record. Set it to the SADMS
  UUID (for example `sadms-inv-<uuid>`) so a re-send alters instead of duplicating. **Verify this on the
  client's Tally release in the test company (§9).** As a second guard, the agent checks whether the voucher
  number already exists before creating.
- **Names are the keys in Tally.** Ledgers and stock items are matched by **exact name**. A retailer
  renamed in SADMS must *alter* the existing ledger, not create a new one. Store the Tally name and GUID
  per SADMS record.
- **Unicode works** (Marathi/Devanagari stock item names). Send UTF-8 and declare the encoding. Check the CA
  test file row with Marathi names (`CA_IMPORT_CHECKLIST.md` check 3).

---

## 3. Target architecture (Level 3)

```
 Office PC (Windows)                                      Hostinger (sadms.shop)
 ┌──────────────────────────────┐   HTTPS, outbound only   ┌────────────────────────────────────────┐
 │ TallyPrime  :9000 (localhost) │                          │ PHP API                                 │
 │      ▲                        │  1. GET  /tally/agent/   │  OrderService / CreditNoteService /     │
 │      │ XML POST               │     jobs  (token)        │  PaymentService / RefundService         │
 │ ┌────┴──────────────────┐     │ ───────────────────────► │      │ same DB transaction               │
 │ │ SADMS Tally Bridge    │     │  ◄─────────────────────  │      ▼                                  │
 │ │ Agent (Windows service│     │   jobs with XML payload  │  tally_sync_outbox (PENDING)            │
 │ │ or scheduled task)    │     │                          │      ▲                                  │
 │ └───────────────────────┘     │  2. POST /tally/agent/   │  Tally Sync screen (admin): status,     │
 │                               │     results              │  errors, retry, mapping, agent health   │
 └──────────────────────────────┘ ───────────────────────► └────────────────────────────────────────┘
```

**Why pull and not push:** shared hosting cannot keep long-running workers or websockets, and it cannot
reach a PC behind NAT. A pull every 1–2 minutes is simple, firewall-friendly, and survives the PC being off.
Jobs wait in the outbox until the PC comes back.

### The outbox pattern (most important design rule)
When an invoice, credit note or payment is created, insert a `tally_sync_outbox` row **inside the same
database transaction**. `InvoiceIssueSnapshot::captureAtIssue()` is already done this way. Then:
- the invoice can never exist without a sync job, and a rolled-back invoice never produces one;
- sync failures never block dispatch, because the agent works the queue later;
- every job has a stable idempotency key (`entity_type + entity_id + action + version`).

**Keep dispatch safe:** build the XML **lazily** when the agent fetches the job, not in the dispatch
transaction. Dispatch only inserts one small row, the same rule the snapshot code follows to keep batch
dispatch cheap.

---

## 4. Data mapping: SADMS → Tally

### 4.1 Masters
| SADMS | Tally master | Key fields | Notes |
|---|---|---|---|
| Retailer (from issue snapshot for vouchers, from live record for master creation) | **Ledger** under group *Sundry Debtors* | Name, mailing name, address, state, pincode, GSTIN, GST registration type (Regular / Unregistered / Composition), "Maintain balances bill-by-bill = Yes", credit period | Name must be unique in Tally. Two shops called "Ganesh Traders" need a suffix, e.g. "Ganesh Traders – Hubli" or the retailer code. Decide the naming rule once. |
| Product | **Stock Item** | Name, base unit, HSN/SAC, GST rate, GST applicability, type of supply = Goods | Only if the client keeps inventory in Tally. Otherwise use **accounting-only invoices** (sales ledger lines, no stock). |
| Unit code (bag, kg, nos, ltr) | **Unit of Measure** | Symbol, formal name, UQC (BAG, KGS, NOS, LTR…) | UQC is needed for GSTR-1 HSN summary. |
| Godown | **Godown** | Name | Only with inventory. Otherwise everything goes to "Main Location". |
| Sales | **Ledger** under *Sales Accounts* | e.g. "Sales – GST" (one), or one per rate ("Sales @5%", "Sales @18%") | **CA decides.** One ledger with item-level GST is the modern default. |
| Output tax | **Ledgers** under *Duties & Taxes*, type GST | "Output CGST", "Output SGST", "Output IGST" | Use the CA's **exact existing names**. Never auto-create tax ledgers. |
| Round off | Ledger under *Indirect Expenses* (or the CA's choice) | "Round Off" | Already stored per invoice (`invoices.round_off`). |
| Payment modes | Cash ledger, bank ledger(s), "UPI Collections" or the bank ledger UPI lands in, "Cheques in Hand" (optional) | | Map each SADMS payment mode to one Tally ledger in settings. |
| Salesman / beat | Cost centre (optional) | | Useful for salesman-wise reports in Tally. Optional, phase 4. |

### 4.2 Transactions
| SADMS event | Tally voucher | Content |
|---|---|---|
| Invoice issued (dispatch) | **Sales** (Item Invoice, or Accounting Invoice if no stock) | Date = IST business date from the snapshot. Voucher number = SADMS invoice number. Party ledger Dr total with bill allocation **New Ref = invoice number**. Item lines with exact taxable value. CGST+SGST or IGST credit. Round off. Narration = SADMS order number and link. |
| Credit note (partial delivery, rejection, return, rate correction) | **Credit Note** | Original invoice number and date (needed for GSTR-1). Reason. Party Cr with bill allocation **Agst Ref = original invoice number**. Item lines reversing taxable value and tax. Stock comes back into the godown only if goods physically came back. |
| Payment received (office, driver at the door: cash/UPI/cheque) | **Receipt** | Party Cr with **Agst Ref = invoice number(s)**. Cash/Bank Dr. Cheque number, date and bank in instrument details. |
| Payment reversed / cheque bounced | Cancel the receipt in Tally if not yet reconciled, or post a reversing **Journal/Receipt** | CA decides. Prefer a reversing entry and keep both, so the audit trail matches SADMS. |
| Refund to retailer | **Payment** voucher | Party Dr, Cash/Bank Cr, Agst Ref the credit note or advance. |
| Advance received before invoice | **Receipt** with bill allocation **Advance** | Adjust it against the invoice later (CA decides). |
| Order cancelled **before** invoice | Nothing | No accounting event. |
| Invoice cancelled **after** sync, GSTR-1 **not** filed | Cancel the voucher in Tally (`ACTION="Cancel"`) | Keep the number; Tally shows it as cancelled. |
| Invoice "cancelled" **after** GSTR-1 filed | **Credit note** for the full value | Never alter or delete a filed invoice. |
| Godown transfer / stock adjustments | Stock Journal / Physical Stock | Only if inventory is kept in Tally. Phase 4+. |

---

## 5. All scenarios and how each must behave

### 5.1 Normal flow
| # | Scenario | Expected behaviour |
|---|---|---|
| S1 | New retailer, first invoice | Agent creates the ledger (with GST details), then the voucher, in one push. The map stores the Tally name and GUID. |
| S2 | Existing retailer, next invoice | Voucher only. Party matched via the stored map, never by guessing the name. |
| S3 | Intra-state (same state as seller) | CGST + SGST lines, IGST 0. Amounts copied from SADMS. |
| S4 | Inter-state | IGST only. |
| S5 | Unregistered retailer (no GSTIN) | Ledger registration type = Unregistered/Consumer. Voucher goes to B2C in GSTR-1. Do not send an empty GSTIN tag. |
| S6 | Composition-dealer retailer | Registration type = Composition. Tax as invoiced. |
| S7 | Line discount | Send the exact `taxable_amount` as the item amount. If Tally recalculates rate × qty, send a discount % or an effective rate. **Test with sample INV-2 line 1 (5 × 200, taxable 900).** |
| S8 | GST-inclusive item rate (e.g. 118 incl.) | Send the exclusive rate (taxable ÷ qty) and the exact taxable value. **Test with INV-2 line 2.** |
| S9 | Round off (+0.17 / −0.xx) | One round-off ledger line per voucher, never per item. |
| S10 | Marathi/Devanagari item names | UTF-8 end to end. They appear correctly and match the existing item, not a duplicate. |
| S11 | Zero-rated / exempt item | GST rate 0, taxability Exempt/Nil per the CA. |
| S12 | Several invoices dispatched in a batch | One job per invoice. Order kept by `created_at`, masters first. |

### 5.2 Changes after the fact
| # | Scenario | Expected behaviour |
|---|---|---|
| S13 | Retailer renamed / address changed in SADMS | Ledger **altered** (via stored GUID/REMOTEID). Old vouchers keep their snapshot buyer details; Tally keeps them as posted. |
| S14 | Retailer GSTIN added later | Ledger altered. Old vouchers are not changed (they were B2C when issued). |
| S15 | Product price or GST rate changed | Future invoices only. Rates come from the order line, never from the product master. |
| S16 | Partial delivery recorded | Credit note for the undelivered qty → Tally Credit Note against the invoice. |
| S17 | Rejection at the door / return | Credit note + stock back to godown (if inventory is kept in Tally). |
| S18 | Invoice cancelled, not yet synced | Job changes to "skip" (nothing ever reached Tally). |
| S19 | Invoice cancelled, synced, GSTR-1 not filed | Cancel job → voucher cancelled in Tally. |
| S20 | Invoice synced and GSTR-1 filed for that month | SADMS **blocks** cancellation and directs the user to a credit note. Add a "GST period locked up to" setting in SADMS. |
| S21 | Someone edited the voucher in Tally manually | SADMS does not overwrite it silently. A later alter job reports "changed in Tally" for review. One-way sync means Tally edits are the CA's responsibility. Document this for the client. |
| S22 | Someone deleted the voucher in Tally | Reconciliation (§8 step 9) shows it missing. Admin re-sends with one click. |

### 5.3 Payments
| # | Scenario | Expected behaviour |
|---|---|---|
| S23 | Full payment at the door (cash) | Receipt, Cash Dr, party Cr Agst Ref invoice. |
| S24 | UPI | Receipt to the mapped UPI/bank ledger, with the UTR in narration. |
| S25 | Cheque (pending clearance) | CA decides: receipt on collection (to "Cheques in Hand" or the bank) or on clearance. SADMS already reserves pending cheques (P21b). |
| S26 | Cheque bounced / payment reversed | Reversal job (cancel, or a reversing entry per the CA's choice). |
| S27 | One payment for several invoices | One receipt with several Agst Ref allocations. |
| S28 | Part payment | Agst Ref for the part amount. Tally shows the rest outstanding. |
| S29 | Advance / on-account payment | Receipt with Advance/On Account allocation. |
| S30 | Refund | Payment voucher. A corrected refund produces a cancel + re-create job pair. |

### 5.4 Failure and operational scenarios
| # | Scenario | Expected behaviour |
|---|---|---|
| S31 | Tally PC off or Tally closed | Jobs wait as PENDING. Agent heartbeat goes stale → SADMS screen shows "Tally offline since…" in red. |
| S32 | Wrong company open / company not loaded | Agent checks the open company name before every batch. Mismatch → stop and report, never post into the wrong books. |
| S33 | New financial year (April) | Settings map date ranges to company names (2026-27, 2027-28). The agent routes each voucher by its date. |
| S34 | Period locked in Tally / books closed | Job FAILED with Tally's message; admin decides. |
| S35 | Duplicate send (network drop after Tally created the voucher but before the ack reached SADMS) | Agent re-checks existence by REMOTEID/voucher number before re-creating → marks SUCCESS, no duplicate. **The most important test.** |
| S36 | Missing master (CA deleted a ledger) | Agent re-creates from the map, or fails clearly if it is a tax ledger (those are never auto-created). |
| S37 | Name clash with an existing Tally ledger not created by SADMS | First-time **mapping wizard**: admin links the SADMS retailer to the existing Tally ledger, so no duplicate party is created. Essential when the client already has years of data in Tally. |
| S38 | Excel batch *and* live sync both used for the same invoices | Prevent it. Once live sync is on for a date, the Excel/XML export marks those invoices "already in Tally" (reuse the overlap warning in `ca_export_batch_invoices`). |
| S39 | Agent token leaked / PC replaced | Admin revokes the token and issues a new one. Tokens are stored hashed. |
| S40 | Two agents running | Jobs leased with an expiry. A second agent gets nothing while the lease is held. |
| S41 | Legacy invoices (before the snapshot table) | Same warning as the Excel export: `LEGACY_NO_BUYER_SNAPSHOT`. Admin confirms before sending. |
| S42 | Opening balances / old outstanding | Not synced. The CA already has them in Tally. Start the sync from a **cut-over date**. |

---

## 6. Decisions to settle with the client and CA first (questionnaire)

Send this to the CA. Every answer becomes a setting or a mapping.

1. **Tally version and edition:** TallyPrime release number? Silver (single user) or Gold (multi-user)? Same
   PC every day, or a Tally server on the LAN?
2. **Company names** per financial year, exactly as they appear in Tally.
3. **Is inventory kept in Tally** (stock items, godowns), or only accounts? *This decides item invoices vs
   accounting invoices.*
4. **Exact ledger names:** sales ledger(s), Output CGST/SGST/IGST, round off, discount (if separate), cash,
   bank(s), UPI, cheques in hand.
5. **Party ledger naming rule** for duplicate shop names; do existing party ledgers need mapping? (S37)
6. **Voucher type names:** "Sales", "Credit Note", "Receipt", or custom types (e.g. "Sales – SADMS")?
   Recommend a **separate voucher type "Sales SADMS"** with manual numbering, so SADMS invoice numbers are
   kept exactly and are easy to filter.
7. **Cut-over date** from which SADMS invoices go to Tally.
8. **E-invoicing (IRN):** is the client's aggregate turnover above ₹5 crore? If yes, **who generates the
   IRN: SADMS or Tally?** The invoice printed by SADMS must carry the IRN and QR code. If Tally generates it
   after import, the SADMS-printed invoice is incomplete. This must be resolved before going live for an
   e-invoice-applicable client. Confirm current thresholds and reporting time limits with the CA; they change.
9. **E-way bill** for consignments above the limit: generated where?
10. **Cheques:** post the receipt on collection or on clearance? Bounced cheque treatment?
11. **After GSTR-1 filing:** confirm "no edits, only credit notes", and who tells SADMS the locked month.
12. **Who looks at sync errors daily**, and who may press "retry"?

---

## 7. Implementation inside SADMS (what to build)

### 7.1 Database (new migration, additive only, same style as `2026_10_04_ca_sales_export_batches.sql`)
```sql
-- tally_settings: one row per tenant
CREATE TABLE IF NOT EXISTS tally_settings (
  tenant_id            CHAR(36)     NOT NULL PRIMARY KEY,
  mode                 ENUM('OFF','XML_FILE','LIVE') NOT NULL DEFAULT 'OFF',
  cutover_date         DATE         NULL,
  gst_locked_until     DATE         NULL,          -- S20
  inventory_in_tally   TINYINT(1)   NOT NULL DEFAULT 0,
  config_json          MEDIUMTEXT   NOT NULL,      -- ledger names, voucher types, payment-mode→ledger, FY→company
  updated_by_user_id   CHAR(36)     NULL,
  updated_at           DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- tally_master_map: SADMS record ↔ Tally master (S2, S13, S37)
CREATE TABLE IF NOT EXISTS tally_master_map (
  tenant_id      CHAR(36)     NOT NULL,
  entity_type    ENUM('RETAILER','PRODUCT','UNIT','GODOWN') NOT NULL,
  entity_id      CHAR(36)     NOT NULL,
  tally_company  VARCHAR(120) NOT NULL,
  tally_name     VARCHAR(200) NOT NULL,
  tally_guid     VARCHAR(100) NULL,
  linked_how     ENUM('CREATED_BY_SADMS','LINKED_EXISTING') NOT NULL,
  synced_at      DATETIME(3)  NULL,
  PRIMARY KEY (tenant_id, entity_type, entity_id, tally_company),
  UNIQUE KEY uq_tally_name (tenant_id, tally_company, entity_type, tally_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- tally_sync_outbox: one job per accounting event (written in the business transaction)
CREATE TABLE IF NOT EXISTS tally_sync_outbox (
  id               CHAR(36)     NOT NULL PRIMARY KEY,
  tenant_id        CHAR(36)     NOT NULL,
  entity_type      ENUM('INVOICE','CREDIT_NOTE','PAYMENT','PAYMENT_REVERSAL','REFUND','RETAILER') NOT NULL,
  entity_id        CHAR(36)     NOT NULL,
  action           ENUM('CREATE','ALTER','CANCEL') NOT NULL,
  version          INT          NOT NULL DEFAULT 1,
  status           ENUM('PENDING','LEASED','SUCCESS','FAILED','SKIPPED','NEEDS_REVIEW') NOT NULL DEFAULT 'PENDING',
  attempts         INT          NOT NULL DEFAULT 0,
  leased_until     DATETIME(3)  NULL,
  leased_by_agent  CHAR(36)     NULL,
  sent_payload_sha256 CHAR(64)  NULL,
  sent_payload     MEDIUMTEXT   NULL,       -- exact XML sent (audit, like ca_export_batches.file_content)
  tally_response   MEDIUMTEXT   NULL,
  tally_voucher_id VARCHAR(60)  NULL,
  last_error       VARCHAR(1000) NULL,
  created_at       DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  completed_at     DATETIME(3)  NULL,
  UNIQUE KEY uq_tally_job (tenant_id, entity_type, entity_id, action, version),
  KEY ix_tally_outbox_status (tenant_id, status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- tally_agents: bridge agent credentials + heartbeat (S31, S39, S40)
CREATE TABLE IF NOT EXISTS tally_agents (
  id             CHAR(36)     NOT NULL PRIMARY KEY,
  tenant_id      CHAR(36)     NOT NULL,
  label          VARCHAR(100) NOT NULL,
  token_sha256   CHAR(64)     NOT NULL UNIQUE,   -- store only the hash; show the token once
  last_seen_at   DATETIME(3)  NULL,
  last_company   VARCHAR(120) NULL,
  agent_version  VARCHAR(20)  NULL,
  revoked_at     DATETIME(3)  NULL,
  created_at     DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```
Write a matching `*.ROLLBACK.sql` (guidance only, drops nothing), add an entry to
`apps/api-php/database/MIGRATIONS.md`, and follow the deploy order in `docs/DEPLOYMENT.md`.
**Migrations first, then the PHP that writes them**, the same lesson as the snapshot release.

### 7.2 Backend classes (`apps/api-php/src/Domain/Tally/…`)
| Class | Job |
|---|---|
| `TallySettings` | Read/validate `config_json`: ledger names, voucher types, FY→company map, payment-mode→ledger. |
| `TallyOutbox::enqueue($type, $id, $action)` | **One INSERT**, called inside existing transactions. Does nothing when mode = OFF or the date is before the cut-over. |
| `TallyXmlBuilder` | Pure functions: `ledgerMaster()`, `stockItemMaster()`, `salesVoucher()`, `creditNoteVoucher()`, `receiptVoucher()`, `paymentVoucher()`, `cancelVoucher()`. Escapes XML, formats dates as `YYYYMMDD` and amounts to 2 dp, and asserts the voucher sums to 0.00 before returning. |
| `TallyVoucherData` | Collects invoice data from the **snapshot** + `order_items` + `invoices` (reuse `CaSalesExportService` queries; don't duplicate tax logic). |
| `TallyResponseParser` | Parses `<CREATED>/<ALTERED>/<ERRORS>/<LINEERROR>/<LASTVCHID>`. Agent and server share the same rules. |
| `TallyAgentService` | Lease jobs (`UPDATE … SET status='LEASED', leased_until=NOW()+5min WHERE status='PENDING' … LIMIT 20`), record results, heartbeat. |
| `TallyReconciliationService` | Compare SADMS invoice totals per day against what the agent reads back from Tally (phase 4). |

**Hooks (one line each, inside the existing transactions):**
- `OrderService::raiseInvoice()` → `enqueue('INVOICE', $invoiceId, 'CREATE')` (next to `InvoiceIssueSnapshot::captureAtIssue`)
- `CreditNoteService::issue()` → `CREDIT_NOTE / CREATE`
- `PaymentService::create()` / `reverse()` → `PAYMENT / CREATE`, `PAYMENT_REVERSAL / CREATE`
- `RefundService::recordCompletedRefund()` / `correctRefund()` → `REFUND …`
- `DeliveryCollectionService` (driver collections), if it records payments outside `PaymentService`
- Retailer update → `RETAILER / ALTER` (version+1)
- Invoice cancel → `CANCEL`, or refusal when `gst_locked_until` covers the invoice date (S20)

### 7.3 Routes (add beside `/ca-export/*` in `src/routes.php`)
| Method & path | Role | Purpose |
|---|---|---|
| `GET/PUT /tally/settings` | SUPER_ADMIN | Mode, cut-over, ledger mapping, FY companies |
| `GET /tally/masters/unmapped` , `POST /tally/masters/link` | SUPER_ADMIN | Mapping wizard (S37) |
| `GET /tally/queue?status=` , `POST /tally/queue/{id}/retry` , `POST /tally/queue/{id}/skip` | SUPER_ADMIN | Error queue screen |
| `GET /tally/export.xml?from=&to=` | SUPER_ADMIN | **Level 2** XML file (same data, same builder) |
| `POST /tally/agents` , `DELETE /tally/agents/{id}` | SUPER_ADMIN | Issue / revoke an agent token |
| `POST /tally/agent/heartbeat` | agent token | Version, open company, Tally reachable? |
| `POST /tally/agent/jobs/lease` | agent token | Get up to N jobs with built XML |
| `POST /tally/agent/jobs/{id}/result` | agent token | Response XML, voucher id, success/fail |

Agent routes use a **separate auth path** (`Authorization: Bearer <agent token>`, hash compared). They never
accept user JWTs, and user routes never accept agent tokens. Rate-limit them. Regenerate
`docs/API-ROUTES.md` afterwards.

### 7.4 Frontend (`apps/web`)
Add a **"Tally Sync"** page next to the existing `CaTallyExportPage.tsx`:
1. **Status card:** agent online/offline (last heartbeat), open company, pending/failed counts.
2. **Settings:** mode, cut-over date, GST lock date, ledger names, payment-mode mapping, FY→company.
3. **Mapping wizard:** unmapped retailers/products, with "link to existing Tally ledger" or "create new".
4. **Queue:** filterable table, Tally error text, Retry / Skip / View XML sent.
5. **Agent tokens:** create (shown once), revoke.
6. On invoice / credit note / payment detail screens: a small badge "In Tally ✓ / Pending / Failed".

### 7.5 The Bridge Agent (runs on the client's Tally PC)
- **Tech choice:** a single self-contained Windows executable is easiest to install. Use **.NET Worker
  Service** or **Node.js packaged to an .exe**, installed as a Windows service. MVP alternative: a PHP or
  PowerShell script run every 2 minutes by Windows Task Scheduler.
- **Loop (every 60–120 s):**
  1. `POST http://127.0.0.1:9000` with a "list companies / current company" request. If Tally is
     unreachable → heartbeat `tally_reachable=false`, sleep.
  2. Heartbeat to SADMS (version, open company).
  3. Lease jobs. For each job, in order:
     - check that the target company is open, otherwise stop (S32);
     - **existence check** by REMOTEID / voucher number (S35); if it exists with the same amount → report SUCCESS;
     - post the masters XML, then the voucher XML;
     - parse the response and report the result (with raw response) to SADMS.
  4. Back off on repeated failures. Never retry a job that failed on validation (bad data) without admin action.
- **Config file:** SADMS URL, agent token (stored with Windows DPAPI, not plain text), Tally port, poll interval.
- **Logs:** rolling local log file plus everything reported to SADMS. Keep no business data locally beyond the current batch.
- **Security:** outbound HTTPS only. Never open port 9000 on the router or Windows firewall to the outside.

---

## 8. Step-by-step plan to follow

### Phase 0: Discovery (1–3 days)
1. Send the §6 questionnaire to the CA. Get answers in writing.
2. Get a **copy/backup of the client's Tally company** and set up a **test company** on a licensed Tally
   install you control. Never test on the live company.
3. List the existing party ledgers and stock items in Tally (export a list). This is needed for the mapping wizard.

### Phase 1: Close out the Excel path (already built; 1–2 days)
4. Have the CA run `CA_IMPORT_CHECKLIST.md` on the synthetic sample in the **test company**.
5. Fix whatever column or format issue comes back (`CaSalesExportProfile.php` is the one place to change;
   bump `VERSION`).
6. Once it passes, the client can **use this monthly immediately** while you build the rest.

### Phase 2: Tally XML file export (1–2 weeks)
7. Build `TallyXmlBuilder`, `TallyVoucherData` and `TallySettings` (+ settings screen) and the
   `/tally/export.xml` route. Start with **Sales vouchers + party ledgers**, then credit notes, then receipts.
8. Unit-test the builder in the `test_*.php` style: every voucher sums to 0.00, dates are IST business
   dates, the INV-2 / INV-3 sample values from the checklist reproduce exactly, and Marathi names are escaped correctly.
9. Import the XML into the test company (Gateway → Import → Transactions). Compare the Day Book, GSTR-1
   report and party outstandings against SADMS for the same period. **Write down every difference and fix it.**
10. Let the CA use the XML file in parallel with Excel for one month. This proves the mapping before any automation.

### Phase 3: Live sync (2–4 weeks)
11. Migration (§7.1) → deploy to production following `docs/DEPLOYMENT.md` (backup, migrations first).
12. Outbox hooks with **mode = OFF** by default. Deploy and confirm dispatch still works and only inserts rows (no-op when OFF).
13. Agent endpoints + token screen + queue screen.
14. Build the agent. Test against the test company on your machine, including the scenarios in §5.4,
    particularly **S35 (duplicate after network drop)**, S31, S32 and S33.
15. Install the agent on the client's PC. Pair it with a token. Run in **"dry run"** mode first (lease jobs,
    build XML, check that the company and masters exist, post nothing).
16. Run the mapping wizard with the client for all existing retailers (S37).
17. Set the cut-over date (e.g. the 1st of next month). Switch mode → LIVE. Watch the queue daily for 2 weeks.
18. Turn off the Excel/XML batch export for dates after the cut-over (S38).

### Phase 4: Payments, reconciliation, extras (1–3 weeks)
19. Receipts / payment reversals / refunds / driver collections.
20. Daily reconciliation: the agent reads Tally's day-wise sales totals and party outstandings back; SADMS
    shows mismatches.
21. Optional: show the Tally outstanding balance next to the retailer credit exposure (`RetailerExposure.php`).
22. Optional: cost centres per salesman, stock journal for godown transfers, e-invoice/IRN decision (§6 Q8).

### Go-live checklist
- [ ] CA signed off the test-company import (Excel and XML) with matching GSTR-1 totals
- [ ] All ledger names in settings exist in the live company (agent pre-check passes)
- [ ] Every active retailer mapped (no accidental new party ledgers)
- [ ] Cut-over date agreed, and nothing before it is in the queue
- [ ] Full backup of the Tally company taken the day before go-live
- [ ] SADMS DB backup + release record per `docs/OPERATIONS.md`
- [ ] Someone named to check the error queue daily
- [ ] Rollback understood: set mode → OFF (jobs keep queuing harmlessly); vouchers in Tally can be deleted
      in a range only before GSTR-1 filing

---

## 9. Sample XML (to adapt and verify in the test company)

> Tag details differ slightly between Tally releases. **Treat these as starting templates and verify each
> one by importing into the test company.** A reliable way to learn the exact shape the client's Tally
> expects: create one voucher manually in Tally, then export it (Day Book → Export → XML) and compare.

### 9.1 Party ledger (master)
```xml
<ENVELOPE>
  <HEADER><TALLYREQUEST>Import Data</TALLYREQUEST></HEADER>
  <BODY><IMPORTDATA>
    <REQUESTDESC>
      <REPORTNAME>All Masters</REPORTNAME>
      <STATICVARIABLES><SVCURRENTCOMPANY>ABC Distributors 2026-27</SVCURRENTCOMPANY></STATICVARIABLES>
    </REQUESTDESC>
    <REQUESTDATA>
      <TALLYMESSAGE xmlns:UDF="TallyUDF">
        <LEDGER NAME="Ganesh Traders - R0012" ACTION="Create" REMOTEID="sadms-ret-6f1c...">
          <NAME.LIST><NAME>Ganesh Traders - R0012</NAME></NAME.LIST>
          <PARENT>Sundry Debtors</PARENT>
          <ISBILLWISEON>Yes</ISBILLWISEON>
          <MAILINGNAME.LIST><MAILINGNAME>Ganesh Traders</MAILINGNAME></MAILINGNAME.LIST>
          <ADDRESS.LIST><ADDRESS>Shop 4, Market Yard</ADDRESS></ADDRESS.LIST>
          <LEDSTATENAME>Maharashtra</LEDSTATENAME>
          <PINCODE>411001</PINCODE>
          <COUNTRYNAME>India</COUNTRYNAME>
          <GSTREGISTRATIONTYPE>Regular</GSTREGISTRATIONTYPE>
          <PARTYGSTIN>27AAAAA1234A1ZO</PARTYGSTIN>
        </LEDGER>
      </TALLYMESSAGE>
    </REQUESTDATA>
  </IMPORTDATA></BODY>
</ENVELOPE>
```
(In some releases the GST details sit inside a dated `LEDGSTREGDETAILS.LIST` block. Export one ledger from
the client's Tally to confirm.)

### 9.2 Sales voucher (item invoice, intra-state; the INV-2 sample from the CA checklist)
```xml
<ENVELOPE>
  <HEADER><TALLYREQUEST>Import Data</TALLYREQUEST></HEADER>
  <BODY><IMPORTDATA>
    <REQUESTDESC>
      <REPORTNAME>Vouchers</REPORTNAME>
      <STATICVARIABLES><SVCURRENTCOMPANY>ABC Distributors 2026-27</SVCURRENTCOMPANY></STATICVARIABLES>
    </REQUESTDESC>
    <REQUESTDATA>
      <TALLYMESSAGE xmlns:UDF="TallyUDF">
        <VOUCHER VCHTYPE="Sales SADMS" ACTION="Create" OBJVIEW="Invoice Voucher View" REMOTEID="sadms-inv-<invoice uuid>">
          <DATE>20260905</DATE>
          <VOUCHERTYPENAME>Sales SADMS</VOUCHERTYPENAME>
          <VOUCHERNUMBER>INV-2</VOUCHERNUMBER>
          <REFERENCE>INV-2</REFERENCE>
          <PARTYLEDGERNAME>Ganesh Traders - R0012</PARTYLEDGERNAME>
          <PARTYNAME>Ganesh Traders</PARTYNAME>
          <PARTYGSTIN>27AAAAA1234A1ZO</PARTYGSTIN>
          <STATENAME>Maharashtra</STATENAME>
          <PLACEOFSUPPLY>Maharashtra</PLACEOFSUPPLY>
          <ISINVOICE>Yes</ISINVOICE>
          <PERSISTEDVIEW>Invoice Voucher View</PERSISTEDVIEW>
          <NARRATION>SADMS order ORD-1042</NARRATION>

          <!-- Party: DEBIT 1403.00 -> ISDEEMEDPOSITIVE Yes, negative amount -->
          <LEDGERENTRIES.LIST>
            <LEDGERNAME>Ganesh Traders - R0012</LEDGERNAME>
            <ISDEEMEDPOSITIVE>Yes</ISDEEMEDPOSITIVE>
            <ISPARTYLEDGER>Yes</ISPARTYLEDGER>
            <AMOUNT>-1403.00</AMOUNT>
            <BILLALLOCATIONS.LIST>
              <NAME>INV-2</NAME><BILLTYPE>New Ref</BILLTYPE><AMOUNT>-1403.00</AMOUNT>
            </BILLALLOCATIONS.LIST>
          </LEDGERENTRIES.LIST>

          <!-- Item line: CREDIT taxable value (repeat per line) -->
          <ALLINVENTORYENTRIES.LIST>
            <STOCKITEMNAME>Sugar 50 kg</STOCKITEMNAME>
            <ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE>
            <RATE>200.00/Bag</RATE>
            <DISCOUNT>10</DISCOUNT>
            <AMOUNT>900.00</AMOUNT>
            <ACTUALQTY>5 Bag</ACTUALQTY>
            <BILLEDQTY>5 Bag</BILLEDQTY>
            <BATCHALLOCATIONS.LIST>
              <GODOWNNAME>Main Location</GODOWNNAME>
              <AMOUNT>900.00</AMOUNT><ACTUALQTY>5 Bag</ACTUALQTY><BILLEDQTY>5 Bag</BILLEDQTY>
            </BATCHALLOCATIONS.LIST>
            <ACCOUNTINGALLOCATIONS.LIST>
              <LEDGERNAME>Sales - GST</LEDGERNAME>
              <ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE>
              <AMOUNT>900.00</AMOUNT>
            </ACCOUNTINGALLOCATIONS.LIST>
          </ALLINVENTORYENTRIES.LIST>
          <!-- ... lines 2 and 3 (200.00, 100.00) ... -->

          <LEDGERENTRIES.LIST>
            <LEDGERNAME>Output CGST</LEDGERNAME><ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE><AMOUNT>101.50</AMOUNT>
          </LEDGERENTRIES.LIST>
          <LEDGERENTRIES.LIST>
            <LEDGERNAME>Output SGST</LEDGERNAME><ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE><AMOUNT>101.50</AMOUNT>
          </LEDGERENTRIES.LIST>
          <!-- Round off only when non-zero; +ve = credit (total rounded up) -->
        </VOUCHER>
      </TALLYMESSAGE>
    </REQUESTDATA>
  </IMPORTDATA></BODY>
</ENVELOPE>
```
Check: −1403.00 + 900 + 200 + 100 + 101.50 + 101.50 = 0.00 ✔

**Without inventory in Tally:** replace `ALLINVENTORYENTRIES.LIST` with a plain
`LEDGERENTRIES.LIST` crediting "Sales - GST" with the total taxable value (accounting invoice).

### 9.3 Receipt against the invoice
```xml
<VOUCHER VCHTYPE="Receipt" ACTION="Create" REMOTEID="sadms-pay-<payment uuid>">
  <DATE>20260910</DATE>
  <VOUCHERTYPENAME>Receipt</VOUCHERTYPENAME>
  <NARRATION>SADMS payment, UPI UTR 4231...</NARRATION>
  <LEDGERENTRIES.LIST>   <!-- party CREDIT -->
    <LEDGERNAME>Ganesh Traders - R0012</LEDGERNAME><ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE><AMOUNT>1403.00</AMOUNT>
    <BILLALLOCATIONS.LIST><NAME>INV-2</NAME><BILLTYPE>Agst Ref</BILLTYPE><AMOUNT>1403.00</AMOUNT></BILLALLOCATIONS.LIST>
  </LEDGERENTRIES.LIST>
  <LEDGERENTRIES.LIST>   <!-- bank/cash DEBIT -->
    <LEDGERNAME>HDFC Bank</LEDGERNAME><ISDEEMEDPOSITIVE>Yes</ISDEEMEDPOSITIVE><AMOUNT>-1403.00</AMOUNT>
  </LEDGERENTRIES.LIST>
</VOUCHER>
```

### 9.4 Credit note against the invoice
Same as the sales voucher with `VCHTYPE="Credit Note"`. Signs are reversed (party credit/positive; sales and
tax debit/negative). The bill allocation is `Agst Ref` = original invoice number. Add the original invoice
number and date (needed for GSTR-1 CDNR) plus the reason.

### 9.5 Cancel a voucher
```xml
<VOUCHER VCHTYPE="Sales SADMS" ACTION="Cancel" DATE="20260905" TAGNAME="Voucher Number" TAGVALUE="INV-2">
  <NARRATION>Cancelled in SADMS: reason ...</NARRATION>
</VOUCHER>
```

### 9.6 Tally's reply (parse every time)
```xml
<RESPONSE>
  <CREATED>1</CREATED><ALTERED>0</ALTERED><DELETED>0</DELETED><LASTVCHID>4217</LASTVCHID>
  <LASTMID>0</LASTMID><COMBINED>0</COMBINED><IGNORED>0</IGNORED><ERRORS>0</ERRORS>
  <CANCELLED>0</CANCELLED><EXCEPTIONS>0</EXCEPTIONS>
</RESPONSE>
```
Success = `ERRORS=0` **and** `CREATED+ALTERED(+CANCELLED) ≥ 1`. Anything else → FAILED with the
`<LINEERROR>` text stored in `last_error`. Common errors: "Ledger 'X' does not exist", "Voucher totals
do not match", "Date is out of range" (wrong FY company, or educational mode).

---

## 10. Testing matrix (before any client go-live)
| Area | Test |
|---|---|
| Builder unit tests | Every scenario in §5.1–5.3 produces a voucher that sums to 0.00 and matches SADMS line values to the paisa |
| Golden files | INV-2 / INV-3 from `CA_IMPORT_CHECKLIST.md` → fixed expected XML; a test fails on any change |
| Test-company import | Day Book, GSTR-1 (B2B/B2CS/CDNR/HSN), party outstanding = SADMS for the test period |
| Idempotency | Kill the agent between Tally create and the SADMS ack → restart → no duplicate (S35) |
| Offline | Tally closed for a day → jobs queue → catch up in order the next morning (S31) |
| Wrong company / FY | Wrong company open → agent refuses. Voucher on 1 April goes to the new company (S32, S33) |
| Unicode | Marathi item and party names round-trip without `?` and without duplicates |
| Load | 500 invoices queued → drained without timeouts (lease in batches of 20) |
| Security | Agent token cannot call user routes; a revoked token gets 401; port 9000 not reachable from outside the PC |
| Regression | Dispatch, credit note and payment flows unchanged with mode OFF and with mode LIVE (`scripts/run_backend_tests.sh`) |

---

## 11. Rough effort (one developer familiar with SADMS)
| Phase | Effort |
|---|---|
| 0 Discovery + test company | 1–3 days |
| 1 Excel test import fixes | 1–2 days |
| 2 XML file export (sales + credit notes + receipts) | 1–2 weeks |
| 3 Live sync (outbox, endpoints, screens, agent, mapping wizard) | 2–4 weeks |
| 4 Reconciliation + extras | 1–3 weeks |

Phase 2 alone often covers most of what a CA needs: one exact import per week, no installation at the client.
Go to Phase 3 only when the client wants entries in Tally the same day.

---

## 12. Risks and how this design handles them
| Risk | Mitigation |
|---|---|
| Duplicate vouchers | Outbox idempotency key + REMOTEID + existence check before create (S35) |
| Wrong books / wrong FY | Explicit `SVCURRENTCOMPANY` + agent pre-check (S32, S33) |
| Tax differences between SADMS and Tally | Send stored amounts. Never recompute. Golden-file tests. |
| Duplicate party ledgers | Mapping wizard + stored `tally_master_map` (S37) |
| Editing filed periods | `gst_locked_until` in SADMS + credit-note-only rule (S20) |
| Dispatch slowed or broken by sync | Outbox insert only. XML built later. Mode OFF switch. |
| Port 9000 exposed | Agent on the same PC, outbound only. Never port-forward. |
| e-Invoice/IRN conflict | Settle in Phase 0 (§6 Q8) before go-live for applicable clients |
