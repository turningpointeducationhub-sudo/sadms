-- Document history (Option B) — one immutable seller-details snapshot per issued invoice/credit note.
--
-- ---------------------------------------------------------------------
-- Why this exists
-- ---------------------------------------------------------------------
--
-- Invoices and credit notes render the seller (tenant) block live, at print time — invoices/credit_notes
-- carry no seller columns of their own. Saving a company-settings change (name, GSTIN, address, logo) was
-- therefore changing what an already-issued document shows on reprint, silently. This table freezes exactly
-- the seller fields the PDF renderer actually prints (DocumentBuilder::headerHtml()/signatureHtml()) at the
-- moment a document is issued, so a reprint always shows what the customer's own copy showed.
--
-- Deliberately additive-only: no column on `invoices`, `credit_notes`, or `tenants` changes; no existing
-- row is touched by this migration. Everything here is new.
--
-- ---------------------------------------------------------------------
-- Shape
-- ---------------------------------------------------------------------
--
-- One shared table (not two) — invoices and credit notes need the identical field set, and the write/read
-- code (Domain/DocumentSellerSnapshot.php) is identical for both; `document_type` + `document_id` is a
-- deliberate, narrow polymorphic key (not a general-purpose pattern elsewhere in this schema), scoped by the
-- UNIQUE(tenant_id, document_type, document_id) constraint that IS this table's entire integrity model:
-- exactly one row can ever exist per real document, and every writer (the at-issue path in
-- OrderService::raiseInvoice()/CreditNoteService::issue(), and the one-time legacy-baseline backfill) relies
-- on that constraint, not on application-level care alone, to make "never overwrite an existing snapshot"
-- true even under a race.
--
-- logo_data_uri is the field that makes "an immutable reference to the logo content" literal rather than
-- aspirational: it is NOT `tenants.logo_url` copied verbatim (a path — uploads never get overwritten in
-- place today, but a path is only ever as immutable as whatever policy governs that directory, now and
-- forever). It is the ALREADY-RENDERED base64 data: URI (`CompanyLogo::dataUri()`'s own output — re-encoded,
-- downscaled to at most 480x160 PNG, the exact bytes the PDF embeds) captured once, at issuance, and stored
-- directly in this row. A reprint of the document never re-reads the uploads directory at all; deleting,
-- replacing, or garbage-collecting the original upload afterward cannot change what an old document shows.
-- `logo_url` is ALSO kept, purely for provenance/audit ("which uploaded file did this come from") — it is
-- never read by the PDF renderer.
--
-- `source` distinguishes a document captured at the moment of its own issuance (`AT_ISSUE` — the normal,
-- ongoing case from the moment the writer code is live) from one captured after the fact, for a document
-- that already existed when this feature was deployed (`LEGACY_BASELINE_CAPTURED` — the one-time backfill;
-- see scripts/backfill_document_seller_snapshots.php). A `LEGACY_BASELINE_CAPTURED` row is explicitly NOT a
-- claim that these were the details the document was actually issued with — `note` says so in plain words
-- for every such row (see the backfill script). Nothing here invents, backdates, or relabels a legacy capture
-- as original issuance-time history.
CREATE TABLE IF NOT EXISTS document_seller_snapshots (
  id                    CHAR(36)      NOT NULL,
  tenant_id             CHAR(36)      NOT NULL,
  document_type         ENUM('INVOICE', 'CREDIT_NOTE') NOT NULL,
  document_id           CHAR(36)      NOT NULL,
  -- Seller fields — exactly the set DocumentBuilder::headerHtml()/signatureHtml() render, nothing more
  -- (state_code, PAN, email are validated on the tenant record but never printed, so they are deliberately
  -- NOT snapshotted here — there would be nothing to freeze that any document ever showed).
  name                  VARCHAR(160)  NOT NULL,
  legal_name            VARCHAR(200)  NULL,
  gstin                 VARCHAR(15)   NULL,
  address_line1         VARCHAR(191)  NULL,
  address_line2         VARCHAR(191)  NULL,
  city                  VARCHAR(80)   NULL,
  pincode               VARCHAR(6)    NULL,
  phone                 VARCHAR(15)   NULL,
  logo_url              VARCHAR(500)  NULL,
  logo_data_uri         MEDIUMTEXT    NULL,
  source                ENUM('AT_ISSUE', 'LEGACY_BASELINE_CAPTURED') NOT NULL,
  captured_by_user_id   CHAR(36)      NULL,
  captured_at           DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  note                  VARCHAR(500)  NULL,
  created_at            DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  -- THE integrity guarantee this whole feature depends on: exactly one snapshot per real document, ever.
  UNIQUE KEY uq_dss_document (tenant_id, document_type, document_id),
  KEY ix_dss_tenant_type (tenant_id, document_type, captured_at),
  CONSTRAINT fk_dss_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
