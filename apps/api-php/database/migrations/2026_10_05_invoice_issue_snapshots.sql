-- Invoice issue snapshot — the buyer details and India business date a tax invoice was issued with
-- (LOCAL ONLY, 2026-10-05; not applied to production).
--
-- Why: until now SADMS kept no copy of the BUYER at invoice time. The invoice PDF and the CA / Tally export
-- both read the live retailer and address rows, so editing a retailer silently changed what an already-issued
-- invoice showed. Seller details already have this protection (document_seller_snapshots, 2026-09-23); this
-- is the buyer-side equivalent, kept to exactly the fields the printed invoice and the CA export use.
--
-- invoice_business_date: invoices.invoice_date is a UTC issuance timestamp (MySQL CURRENT_TIMESTAMP) with no
-- explicit business date. This column freezes the Asia/Kolkata calendar date of that same timestamp at issue,
-- so the PDF and the export print the same date. The timestamp itself is unchanged.
--
-- Written ONCE, by OrderService::raiseInvoice() via InvoiceIssueSnapshot::captureAtIssue(), inside the same
-- transaction as the invoice row. No code path updates or deletes a row. NOT backfilled: an invoice issued
-- before this table existed has no row and is treated as legacy (current-data fallback + warning) — a
-- backfill would record today's retailer details as if they were historical.
--
-- Additive only. No existing table or row changes. Deliberately no foreign keys (same reason as a plain
-- reference: avoids collation coupling with older test schemas); invoices are never hard-deleted.
--
-- DEPLOY ORDER: apply this BEFORE the code that writes it, or order dispatch will fail (the capture runs in
-- the dispatch transaction and an error rolls the dispatch back).
CREATE TABLE IF NOT EXISTS invoice_issue_snapshots (
  invoice_id             CHAR(36)     NOT NULL,
  tenant_id              CHAR(36)     NOT NULL,
  retailer_id            CHAR(36)     NOT NULL,
  party_name             VARCHAR(200) NOT NULL,
  gstin                  VARCHAR(15)  NULL,
  delivery_address_id    CHAR(36)     NULL,
  address_line1          VARCHAR(191) NULL,
  city                   VARCHAR(80)  NULL,
  pincode                VARCHAR(6)   NULL,
  state_code             VARCHAR(2)   NULL,
  invoice_business_date  DATE         NOT NULL,
  business_timezone      VARCHAR(40)  NOT NULL,
  captured_at            DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (invoice_id),
  KEY ix_invoice_issue_snapshots_tenant_date (tenant_id, invoice_business_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
