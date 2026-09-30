# Company settings vs already-issued documents — how it works today, and the owner's options

Status: **owner choice pending. Production settings are unchanged; nothing is saved until the owner decides.**
Local proof: `test_company_logo.php` (11/11 on PHP 8.2 with mPDF), 12 PDFs rendered and inspected (`.release-audit/release-packages/samples/`).

## Facts (verified)
* **Documents are rendered on demand from the tenant record at the moment of printing.** `invoices` and `credit_notes` have **no seller columns** (checked against production's live DDL). Nothing about the seller is stored per document.
* Production's tenant record has **never been modified**: `created_at = updated_at = 2026-08-03 16:32`, zero audit entries about it, and no screen or route could change it until P1. The first invoice was created 2026-09-01 (681 invoices at 2026-09-22; 37 invoice prints are logged, last on 2026-09-10; **0 credit notes**).
  → Every invoice printed so far was rendered with **exactly the record as it is today**: company name only (legal name = name), no GSTIN, no address, no phone, no logo. This is direct evidence, not an assumption — but it is evidence about the *record*, not a recovered copy of any printed sheet.
* Stored tax data on each document (`is_inter_state`, `place_of_supply`, every monetary column) is frozen at issue and **never recomputed at print time**.

## What each setting changes, for documents that already exist
| Setting | Printed where | On **reprint of an already-issued** invoice / credit note / PO / challan | Affects tax or stored data? |
|---|---|---|---|
| Company name | header (bold) + "For <name>" signature | **changes** | no |
| Legal name | header line "Legal name: …" (only if different from the name) | **appears** | no |
| GSTIN | header ("GSTIN …") | **appears** — old invoices would show a GSTIN they were never printed with | no |
| Address line 1 / 2, city, pincode | header | **appears** (line 2 was collected but not printed before this change) | no |
| Phone | header | **appears** | no |
| Logo | header, left of the name (JPEG/PNG/WebP/GIF/BMP; HEIC/AVIF/TIFF stored but not printed) | **appears** | no |
| PAN, email | **not printed anywhere** | none | no |
| State code | **not printed**; documents use the stored place of supply | none on existing documents | **yes for NEW orders/invoices only**: CGST+SGST vs IGST (the screen forces a confirmation) |
Saving never edits a stored invoice/credit note/order/payment, never recalculates tax, and is audited (`audit_logs`, from/to).

## Option A — Reprint with current details (**implemented; today's behaviour**)
Every reprint, of any date, shows what is saved now. Simple, no schema change, nothing to maintain.
Consequence to accept: after the owner saves a GSTIN and address, a reprint of a **September invoice** shows a GSTIN and address that were **not on the copy the customer originally received**. Nothing on the PDF says so. If the owner needs old invoices to reproduce what was issued, choose B.

## Option B — Preserve the seller details captured at issuance
New table `document_seller_snapshots` (draft in `drafts/document_seller_snapshots.sql`, **not part of any package**): one row per document with the seven printed fields + `source` (`AT_ISSUE` | `CAPTURED_BEFORE_CHANGE` | `OWNER_ATTESTED`) + who/when. Renderers use the snapshot when one exists.
* **New documents:** a snapshot row is written in the same transaction as the document. Credit notes: one call inside `CreditNoteService::issue()` (not a protected file). **Invoices: `OrderService::raiseInvoice()` is a protected file — this needs your explicit approval before I touch it.**
* **Older documents (no snapshot) — choose one:**
  1. **B1 "Freeze the current record before P1 is used" — recommended if you want old invoices to stay as printed.** Before the owner saves any new company detail, a one-time step writes a snapshot for every existing invoice from the *current* tenant record, labelled `CAPTURED_BEFORE_CHANGE`. This is honest because of the evidence above (record untouched since before the first invoice) and must be **worded as "record as it stood before company settings were first edited"**, never as "original issued values". Must run **before** the first save; afterwards the evidence is gone and only B2/B3 remain.
  2. **B2 "Current details + a visible label":** old documents keep using current details but print a small line such as "Seller details shown are as of <date of last settings change>". Truthful, no backfill, but old invoices still show details they did not originally carry.
  3. **B3 "Owner-attested backfill":** the owner states, per period, what was in force; the system stores it as `OWNER_ATTESTED` with the attester and date. Only for facts the owner can vouch for; the system will not invent values.
* Not offered: silently "recreating" historical details from today's values.

## Decision needed
1. **A** (reprints show current details), or **B**?
2. If **B**: which handling for documents without a snapshot (**B1 / B2 / B3**), and approval to add a snapshot call to the protected `OrderService::raiseInvoice()`.
3. **Timing:** if B1, the freeze must happen **before the owner saves the first company detail** — so decide before P1 is used, not after. (P1 can be deployed without the owner saving anything.)
