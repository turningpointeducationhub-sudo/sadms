-- Vehicle Planning Phase 2 — widen number_sequences.document_type.
--
-- Discovered while implementing VehiclePlanService::create(): production's
-- `number_sequences.document_type` column is a strict
-- ENUM('PURCHASE_ORDER','INVOICE','DELIVERY_CHALLAN','CREDIT_NOTE') — it
-- does NOT include 'VEHICLE_PLAN'. The Phase 1 design-validation pass
-- assumed DocumentNumber::next($tenantId, 'VEHICLE_PLAN', 'VP') would work
-- as a drop-in reuse ("no new numbering table, no new class"), which is
-- still true for the class and table — but the column itself needs widening
-- first, or the very first vehicle plan ever created would fail outright
-- with a data-truncated-for-enum error.
--
-- Additive only: adds one enum value, does not remove or reorder the
-- existing four, does not touch any existing number_sequences row.
-- MODIFY COLUMN with a superset of the current enum is itself idempotent —
-- running this twice produces the identical column definition both times,
-- confirmed by actually running it twice against a local copy of the
-- production shape (not merely assumed), same standard this project's other
-- migrations hold themselves to.
--
-- NOT executed against production by this change (Phase 2 is a local-only
-- implementation turn). Apply the same way any other schema change here has
-- been applied: backup the live database first, then run this file.

ALTER TABLE number_sequences
  MODIFY COLUMN document_type
    ENUM('PURCHASE_ORDER','INVOICE','DELIVERY_CHALLAN','CREDIT_NOTE','VEHICLE_PLAN')
    NOT NULL;
