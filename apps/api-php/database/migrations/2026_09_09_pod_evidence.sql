-- Vehicle Planning Phase 6E1 — Proof of Delivery: Private Storage, Metadata,
-- and Secure Serving Foundation.
--
-- Wholly additive, new table. No column on `orders`, `vehicle_plans`, or
-- `delivery_events` is touched, and this table carries no order-status or
-- financial column of any kind — it has zero relationship to stock,
-- invoices, payments, outstanding, or targets. It exists purely to record
-- WHERE a piece of Driver-submitted delivery evidence (a photo or a
-- signature) is stored and which delivery_events row it belongs to.
--
-- storage_key/mime_type/byte_size/sha256 are NOT NULL from row creation
-- (unlike an earlier draft of this design): PodEvidenceService only ever
-- INSERTs a row once full in-memory validation, re-encoding, and EXIF
-- stripping of the uploaded content has already succeeded — see that
-- class's own doc comment for the exact "process fully in memory first,
-- reserve second, write third, flip status last" ordering this depends on.
-- `status` starting at PENDING_UPLOAD therefore never means "we don't yet
-- know if this content is valid" — it means "the row is durably committed,
-- but the confirmed-good bytes have not yet been confirmed written to
-- disk", which is the one and only thing that can still fail from here.
--
-- delivery_event_id is nullable, and is intentionally always populated by
-- this implementation's actual write path (see PodEvidenceService::stage())
-- — the column stays nullable only as schema-level flexibility for a
-- design this codebase might reasonably grow into later, never because any
-- current caller leaves it unset. order_id, by contrast, is NOT NULL: it
-- is always known immediately (an order has exactly one active plan
-- membership) and is the one field every authorization check can rely on
-- unconditionally.
--
-- FK RESTRICT throughout (the plain, no-ON-DELETE-clause default) —
-- evidence must never silently vanish via a parent-row cascade. Mirrors
-- vehicle_plans.completed_by_user_id's own existing shape (Phase 6D1) and
-- delivery_events' own order/driver/user FKs (Phase 6A) exactly.
--
-- ---------------------------------------------------------------------
-- One-active-signature-per-delivery-event uniqueness — deliberately NOT a
-- generated/virtual column. That approach was proposed in the Phase 6E
-- audit and explicitly rejected before this phase began: unverified for
-- this exact combination on this production MariaDB version, and the
-- codebase's own established precedent (delivery_events' own migration doc
-- comment) already documents that MariaDB forbids ANY generated/virtual
-- column on a table carrying an ON DELETE CASCADE/SET NULL FK. This
-- table's FKs are all plain RESTRICT, so that specific restriction may not
-- even apply here — but the instruction for this phase was to avoid the
-- unverified pattern regardless of whether it might work, not to re-litigate
-- whether it would.
--
-- Instead: `active_signature_event_id` is a plain, application-maintained
-- nullable column, set by PodEvidenceService to the owning
-- delivery_event_id ONLY when a SIGNATURE row reaches ATTACHED and is not
-- soft-deleted, and cleared back to NULL the moment that row is
-- soft-deleted (freeing the slot for a later correction). It is NULL in
-- every other state: PENDING_UPLOAD, STAGED, any DELIVERY_PHOTO/
-- EXCEPTION_PHOTO row regardless of status, or a soft-deleted SIGNATURE.
-- UNIQUE(active_signature_event_id) then only actually constrains the "one
-- CURRENT attached signature per event" case, via SQL's ordinary
-- NULL-never-equals-NULL unique-index semantics — the exact same idiom
-- delivery_events' own uq_delivery_events_stop_arrival already relies on in
-- production, just against a column this application maintains explicitly
-- rather than one derived by a generated expression.
--
-- No max-count DB constraint for DELIVERY_PHOTO (cap 3) or EXCEPTION_PHOTO
-- (cap 1) — MySQL/MariaDB has no native "at most N rows" constraint, so
-- these are enforced in PodEvidenceService under the short attach
-- transaction. The N=3 case has a small, deliberately-accepted race window
-- under adversarial concurrency (two finalize calls both passing a
-- COUNT<3 check); the N=1 signature case does not, because it is backed by
-- this real UNIQUE constraint instead.
--
-- No historical backfill: no delivery predates this table, so every
-- existing delivery_events row simply has zero pod_evidence rows until a
-- Driver uploads one, exactly the same "no rows yet is not an error"
-- precedent delivery_events itself established for pre-Phase-6B plans.

CREATE TABLE IF NOT EXISTS pod_evidence (
  id                         CHAR(36)      NOT NULL,
  tenant_id                  CHAR(36)      NOT NULL,
  delivery_event_id          CHAR(36)      NULL,
  order_id                   CHAR(36)      NOT NULL,
  evidence_type              ENUM('DELIVERY_PHOTO', 'SIGNATURE', 'EXCEPTION_PHOTO') NOT NULL,
  status                     ENUM('PENDING_UPLOAD', 'STAGED', 'ATTACHED') NOT NULL DEFAULT 'PENDING_UPLOAD',
  upload_token                CHAR(36)      NOT NULL,
  request_fingerprint        CHAR(64)      NOT NULL,
  storage_key                VARCHAR(255)  NOT NULL,
  mime_type                  VARCHAR(100)  NOT NULL,
  byte_size                  INT UNSIGNED  NOT NULL,
  sha256                     CHAR(64)      NOT NULL,
  -- One-active-signature marker only — see the uniqueness note above.
  -- Never business data in its own right; application code both sets and
  -- clears it, never a client, never a query result surfaced in a DTO.
  active_signature_event_id  CHAR(36)      NULL,
  uploaded_by_user_id        CHAR(36)      NOT NULL,
  created_at                 DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  attached_at                DATETIME(3)   NULL,
  deleted_at                 DATETIME(3)   NULL,
  PRIMARY KEY (id),
  -- Idempotent retry backstop — a client-generated token reused across a
  -- retry resolves to the SAME row rather than a duplicate, race-safe
  -- under concurrent retries, not merely an application check-then-insert.
  -- Mirrors delivery_events.uq_delivery_events_idempotency exactly.
  UNIQUE KEY uq_pod_evidence_upload_token (tenant_id, upload_token),
  UNIQUE KEY uq_pod_evidence_active_signature (active_signature_event_id),
  KEY ix_pod_evidence_event (delivery_event_id, evidence_type),
  KEY ix_pod_evidence_order (order_id, created_at),
  -- Orphan-report/reconciliation queries (Vehicle Planning Phase 6E1 —
  -- read-only dry-run utility, no automatic deletion) scan by this.
  KEY ix_pod_evidence_status (status, created_at),
  CONSTRAINT fk_pod_evidence_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_pod_evidence_event  FOREIGN KEY (delivery_event_id) REFERENCES delivery_events (id),
  CONSTRAINT fk_pod_evidence_order  FOREIGN KEY (order_id) REFERENCES orders (id),
  CONSTRAINT fk_pod_evidence_user   FOREIGN KEY (uploaded_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
