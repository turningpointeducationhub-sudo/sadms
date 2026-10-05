-- CA / Tally sales export — export history (LOCAL ONLY, 2026-10-04; not applied to production).
--
-- Additive only: two new tables, no existing table or row is touched. The export itself never writes to
-- invoices, order_items, orders, payments, credit_notes or retailers — it only reads them.
--
-- ca_export_batches keeps the EXACT bytes of every generated workbook (file_content), so "re-download the
-- original batch" returns the file the CA was actually given, never a regeneration against data that may have
-- changed since. Stored in the database rather than under uploads/ because the daily automated backup covers
-- the database; uploads/ is not backed up off-host (see P15 backup notes).
--
-- import_status keeps "file generated" separate from "CA confirmed imported": a row starts GENERATED and only
-- an explicit admin action records CA_CONFIRMED_IMPORTED. Downloading a file never changes it, and nothing
-- here can prevent the same invoices being imported into Tally twice — overlap is only warned about.
CREATE TABLE IF NOT EXISTS ca_export_batches (
  id                       CHAR(36)      NOT NULL,
  tenant_id                CHAR(36)      NOT NULL,
  batch_number             INT           NOT NULL,
  profile_version          VARCHAR(60)   NOT NULL,
  date_from                DATE          NOT NULL,
  date_to                  DATE          NOT NULL,
  retailer_id              CHAR(36)      NULL,
  invoice_count            INT           NOT NULL,
  line_count               INT           NOT NULL,
  total_invoice_value      DECIMAL(14,2) NOT NULL,
  total_taxable_value      DECIMAL(14,2) NOT NULL,
  file_name                VARCHAR(160)  NOT NULL,
  file_sha256              CHAR(64)      NOT NULL,
  file_bytes               INT           NOT NULL,
  file_content             MEDIUMBLOB    NOT NULL,
  -- Validation issues and excluded invoices as they stood at generation time (JSON), kept with the batch so
  -- the history shows what the admin was told when the file was made.
  issues_json              MEDIUMTEXT    NULL,
  overlap_json             MEDIUMTEXT    NULL,
  generated_by_user_id     CHAR(36)      NOT NULL,
  generated_at             DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  import_status            ENUM('GENERATED','CA_CONFIRMED_IMPORTED') NOT NULL DEFAULT 'GENERATED',
  ca_confirmed_by_user_id  CHAR(36)      NULL,
  ca_confirmed_at          DATETIME(3)   NULL,
  ca_confirmation_note     VARCHAR(500)  NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ca_export_batch_number (tenant_id, batch_number),
  KEY ix_ca_export_batches_tenant_generated (tenant_id, generated_at),
  CONSTRAINT fk_ca_export_batches_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which invoices went into which batch — the basis of the overlap warning.
CREATE TABLE IF NOT EXISTS ca_export_batch_invoices (
  batch_id        CHAR(36)    NOT NULL,
  tenant_id       CHAR(36)    NOT NULL,
  invoice_id      CHAR(36)    NOT NULL,
  invoice_number  VARCHAR(40) NOT NULL,
  PRIMARY KEY (batch_id, invoice_id),
  KEY ix_ca_export_batch_invoices_invoice (tenant_id, invoice_id),
  CONSTRAINT fk_ca_export_batch_invoices_batch FOREIGN KEY (batch_id) REFERENCES ca_export_batches (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
