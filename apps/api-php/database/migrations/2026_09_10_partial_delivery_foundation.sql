-- Vehicle Planning Phase 7B — Partial Delivery: Data Foundation.
--
-- Purely additive: three wholly NEW tables. Zero ALTER against orders,
-- order_items, delivery_events, invoices, retailers, or any other existing
-- table. order_items.quantity remains the sole, immutable record of what
-- was originally ordered — nothing in this migration ever rewrites it, and
-- no historical row anywhere is touched or backfilled by running this file.
-- Existing DELIVERED orders remain valid with zero rows in any table
-- created here; that absence is itself meaningful (see
-- DeliveryItemProgressService's own doc comment for exactly how "no rows"
-- is distinguished from "some rows").
--
-- This phase implements ONLY the schema approved in
-- docs/PHASE7A_PARTIAL_DELIVERY_DESIGN.md (Option A accounting, Option 2
-- order-status model, two-step stock return). No write path, no Admin
-- action, no Tally logic, and no change to OrderService/OrderStatus/
-- DriverPortalService/PaymentService/VehiclePlanService/PodEvidenceService
-- exists yet — those are 7C+.
--
-- Idempotent as a whole: every table below is `CREATE TABLE IF NOT
-- EXISTS`, so re-running this file against a database that already has it
-- fully applied is a clean no-op (no per-column ALTER dance is needed here
-- the way 2026_09_10_delivery_events_pod_exceptions.sql needed one — that
-- file was adding columns to an EXISTING table; every table in THIS file
-- is brand new, so "does the whole table already exist" is the only
-- idempotency check required).
--
-- ---------------------------------------------------------------------
-- delivery_event_items
-- ---------------------------------------------------------------------
--
-- One row per (delivery_events attempt) x (order_items line) result.
-- `ordered_qty` is a historical SNAPSHOT of order_items.quantity as it
-- stood at the time of THIS attempt (denormalized on purpose — never
-- recomputed by joining to the live order_items row later, so a report
-- built from this table next year reads correctly even if order_items
-- somehow changed, which the application itself must never allow but this
-- table does not depend on that promise to stay honest). The same
-- ordered_qty value is expected to repeat, unchanged, across every attempt
-- row for a given order_item_id — it is NOT "remaining as of this
-- attempt"; see DeliveryItemProgressService for how remaining quantity is
-- actually derived (a cross-row SUM over delivered_qty, computed at read
-- time, never stored here).
--
-- The UNIQUE constraint is scoped to (delivery_event_id, order_item_id),
-- NOT globally per order_item_id — an order_item is expected to appear in
-- multiple delivery_event_items rows over time, once per delivery attempt
-- (e.g. attempt 1: delivered 6 of 10; attempt 2, a later delivery_events
-- row: delivered the remaining 4). What the unique constraint actually
-- prevents is a single attempt claiming two different outcomes for the
-- same line.
--
-- delivered_qty + rejected_qty <= ordered_qty is enforced per-row by a
-- CHECK constraint (a single attempt cannot claim to have resolved more
-- than the full original order line). Cumulative correctness ACROSS
-- attempts (the sum of every delivered_qty for an order_item_id must never
-- exceed order_items.quantity) cannot be expressed as a table CHECK
-- (MySQL/MariaDB CHECK constraints cannot reference other rows) and is
-- deliberately left to application logic in Phase 7C, executed inside the
-- same row-locked orders transaction OrderService::transition() already
-- uses today — see docs/PHASE7A_PARTIAL_DELIVERY_DESIGN.md section 15.
--
-- return_status models the two-step stock-return decision from the 7A
-- design (section 6): PENDING_RETURN never touches products.stock_qty by
-- itself; only a future, explicit Admin/Godown confirmation action (7F,
-- not built yet) moves a row to RETURN_CONFIRMED and is the one thing that
-- restores stock. WRITTEN_OFF covers goods damaged/lost before physically
-- returning, so Admin is never forced into a fictitious stock restoration.
-- The CHECK below keeps return_status logically tied to whether this row
-- actually rejected anything at all.
--
-- rejection_reason is required (CHECK-enforced) exactly when rejected_qty
-- > 0, mirroring the same flag/reason-pairing CHECK idiom
-- chk_delivery_events_photo_exception_reason already established on
-- delivery_events itself (Phase 6E3A) — the driver's own free-text reason
-- field, VARCHAR(200) sized identically to that phase's photo/signature
-- exception reason columns.
--
-- FKs are plain RESTRICT (no ON DELETE clause) throughout, mirroring
-- pod_evidence's own FKs into delivery_events/orders/tenants (Phase 6E1):
-- a partial-delivery record is an audit fact and must never silently
-- vanish via a parent-row cascade.

CREATE TABLE IF NOT EXISTS delivery_event_items (
  id                 CHAR(36)      NOT NULL,
  tenant_id          CHAR(36)      NOT NULL,
  delivery_event_id  CHAR(36)      NOT NULL,
  order_item_id      CHAR(36)      NOT NULL,
  ordered_qty        DECIMAL(14,3) NOT NULL,
  delivered_qty      DECIMAL(14,3) NOT NULL DEFAULT 0.000,
  rejected_qty       DECIMAL(14,3) NOT NULL DEFAULT 0.000,
  rejection_reason   VARCHAR(200)  NULL,
  return_status      ENUM('NONE', 'PENDING_RETURN', 'RETURN_CONFIRMED', 'WRITTEN_OFF') NOT NULL DEFAULT 'NONE',
  created_at         DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_delivery_event_items_event_item (delivery_event_id, order_item_id),
  -- Required so the order_item_id FK has a leftmost-column index of its
  -- own (the UNIQUE key above covers delivery_event_id as leftmost, not
  -- order_item_id) — not redundant with the tenant-prefixed index below,
  -- which exists for a different (tenant-scoped access) purpose.
  KEY ix_delivery_event_items_order_item (order_item_id),
  KEY ix_delivery_event_items_tenant_event (tenant_id, delivery_event_id),
  KEY ix_delivery_event_items_tenant_order_item (tenant_id, order_item_id),
  -- Backs the future 7F "list this tenant's rows still awaiting a
  -- physical-return decision" query.
  KEY ix_delivery_event_items_return_status (tenant_id, return_status, created_at),
  CONSTRAINT fk_delivery_event_items_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_delivery_event_items_event  FOREIGN KEY (delivery_event_id) REFERENCES delivery_events (id),
  CONSTRAINT fk_delivery_event_items_order_item FOREIGN KEY (order_item_id) REFERENCES order_items (id),
  CONSTRAINT chk_delivery_event_items_qty_non_negative CHECK (delivered_qty >= 0 AND rejected_qty >= 0),
  CONSTRAINT chk_delivery_event_items_qty_within_ordered CHECK (delivered_qty + rejected_qty <= ordered_qty),
  CONSTRAINT chk_delivery_event_items_reason_pairing CHECK (
    (rejected_qty > 0 AND rejection_reason IS NOT NULL)
    OR (rejected_qty = 0 AND rejection_reason IS NULL)
  ),
  CONSTRAINT chk_delivery_event_items_return_status_pairing CHECK (
    (rejected_qty = 0 AND return_status = 'NONE')
    OR (rejected_qty > 0 AND return_status <> 'NONE')
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- credit_notes / credit_note_items
-- ---------------------------------------------------------------------
--
-- Foundation for the approved Option A accounting model: the original
-- invoice raised at dispatch (OrderService::raiseInvoice(), unchanged) is
-- never shrunk or rewritten; a credit note is a wholly separate document
-- that later adjusts it down for rejected/permanently-undelivered
-- quantity. No credit-note business logic (numbering, finalization,
-- posting to retailers.outstanding_amount) is implemented in this phase —
-- these tables exist only so 7C+ has somewhere additive to write to.
--
-- Column shapes deliberately mirror invoices/order_items exactly (same
-- DECIMAL(14,2) money / DECIMAL(5,2) rate / DECIMAL(14,3) quantity
-- precision, same is_inter_state/place_of_supply pair governing
-- CGST+SGST-vs-IGST split) rather than inventing a second, incompatible
-- tax representation — see the Phase 7B audit of order_items/invoices'
-- actual production column definitions this migration was written
-- against.
--
-- credit_notes.status is DRAFT/ISSUED/CANCELLED — a future workflow
-- placeholder only; nothing in this phase ever writes anything but the
-- table's own DEFAULT 'DRAFT', since no service creates rows here yet.
--
-- credit_notes intentionally has NO UNIQUE(order_id) (unlike
-- invoices.uq_invoice_order) — an order may reasonably need more than one
-- credit note over time (e.g. one per closed delivery attempt), unlike the
-- strict one-invoice-per-order rule.
--
-- Customer-credit/advance-balance accounting (Phase 7B business decision
-- #4: excess payment after a credit note becomes a customer credit/advance
-- balance, never a negative retailers.outstanding_amount and never an
-- automatic refund) is DELIBERATELY NOT modeled by a new table here — see
-- the Phase 7B FINAL RETURN / docs for why a future dedicated ledger table
-- is recommended instead of forcing this into credit_notes now. Nothing in
-- this migration blocks that future table from being added additively
-- later.

CREATE TABLE IF NOT EXISTS credit_notes (
  id                  CHAR(36)      NOT NULL,
  tenant_id           CHAR(36)      NOT NULL,
  order_id            CHAR(36)      NOT NULL,
  invoice_id          CHAR(36)      NOT NULL,
  retailer_id         CHAR(36)      NOT NULL,
  credit_note_number  VARCHAR(40)   NOT NULL,
  status              ENUM('DRAFT', 'ISSUED', 'CANCELLED') NOT NULL DEFAULT 'DRAFT',
  reason              VARCHAR(500)  NULL,
  is_inter_state      TINYINT(1)    NOT NULL DEFAULT 0,
  place_of_supply     VARCHAR(2)    NULL,
  subtotal            DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  discount_amount     DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  taxable_amount      DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  cgst_amount         DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  sgst_amount         DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  igst_amount         DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  cess_amount         DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  round_off           DECIMAL(6,2)  NOT NULL DEFAULT 0.00,
  total_amount        DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  created_by_user_id  CHAR(36)      NOT NULL,
  created_at          DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at          DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  finalized_at        DATETIME(3)   NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_credit_notes_number (tenant_id, credit_note_number),
  KEY ix_credit_notes_tenant_order (tenant_id, order_id),
  KEY ix_credit_notes_invoice (invoice_id),
  KEY ix_credit_notes_tenant_retailer (tenant_id, retailer_id, created_at),
  KEY ix_credit_notes_tenant_status (tenant_id, status, created_at),
  CONSTRAINT fk_credit_notes_tenant     FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE,
  CONSTRAINT fk_credit_notes_order      FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE,
  CONSTRAINT fk_credit_notes_invoice    FOREIGN KEY (invoice_id) REFERENCES invoices (id),
  CONSTRAINT fk_credit_notes_retailer   FOREIGN KEY (retailer_id) REFERENCES retailers (id),
  CONSTRAINT fk_credit_notes_created_by FOREIGN KEY (created_by_user_id) REFERENCES users (id),
  CONSTRAINT chk_credit_notes_amounts_non_negative CHECK (
    subtotal >= 0 AND taxable_amount >= 0 AND total_amount >= 0
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS credit_note_items (
  id                      CHAR(36)      NOT NULL,
  credit_note_id          CHAR(36)      NOT NULL,
  order_item_id           CHAR(36)      NOT NULL,
  delivery_event_item_id  CHAR(36)      NULL,
  quantity                DECIMAL(14,3) NOT NULL,
  rate                    DECIMAL(14,2) NOT NULL,
  discount_amount         DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  tax_rate                DECIMAL(5,2)  NOT NULL,
  cess_rate               DECIMAL(5,2)  NOT NULL DEFAULT 0.00,
  taxable_amount          DECIMAL(14,2) NOT NULL,
  cgst_amount             DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  sgst_amount             DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  igst_amount             DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  cess_amount             DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  line_total              DECIMAL(14,2) NOT NULL,
  created_at              DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  KEY ix_credit_note_items_note (credit_note_id),
  KEY ix_credit_note_items_order_item (order_item_id),
  KEY ix_credit_note_items_delivery_item (delivery_event_item_id),
  -- Items belong to their parent document exactly like order_items does
  -- to orders (fk_items_order ON DELETE CASCADE) — no independent
  -- existence without the credit note that lists them.
  CONSTRAINT fk_credit_note_items_note          FOREIGN KEY (credit_note_id) REFERENCES credit_notes (id) ON DELETE CASCADE,
  CONSTRAINT fk_credit_note_items_order_item    FOREIGN KEY (order_item_id) REFERENCES order_items (id),
  CONSTRAINT fk_credit_note_items_delivery_item FOREIGN KEY (delivery_event_item_id) REFERENCES delivery_event_items (id),
  CONSTRAINT chk_credit_note_items_quantity_positive CHECK (quantity > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
