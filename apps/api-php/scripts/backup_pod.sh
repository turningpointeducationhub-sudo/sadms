#!/usr/bin/env bash
#
# Vehicle Planning Phase 6E4 — Automated POD Backup.
#
# Backs up the two independent halves of Proof-of-Delivery data as ONE
# logical, timestamped set:
#   A. a full database dump (covers pod_evidence + delivery_events'
#      association/exception columns, along with everything else — this
#      script does not attempt to dump a narrower subset; a partial-schema
#      dump would be a second, DIFFERENT kind of insufficiency to the
#      "DB-only is insufficient" problem this phase exists to fix)
#   B. a tar of the private evidence files under storage/pod_evidence/
#   C. a manifest recording checksums, counts, and how the run went
#
# This is deliberately NOT a transactional, single-point-in-time snapshot
# of "the database AND the filesystem together" — ordinary shared hosting
# (confirmed: no LVM/ZFS snapshot capability, no --single-transaction
# guarantee beyond what mysqldump itself provides for InnoDB) cannot offer
# that. What this script DOES guarantee: both artifacts are captured in
# the same run, seconds apart, both verified structurally sound before the
# run is ever reported successful — a crash-consistent operational backup,
# not a point-in-time consistent one. See docs/POD_BACKUP_RECOVERY.md for
# what that distinction means for recovery.
#
# Never touches storage/pod_evidence/ (read-only tar source) or any
# pod_evidence/delivery_events row (mysqldump is read-only). Never deletes
# anything from a PREVIOUS run — only ever cleans up the CURRENT run's own
# partial artifacts if that run itself fails partway through.
#
# Usage: scripts/backup_pod.sh
# Exit codes: 0 success, non-zero on any failure (see log output for which step).

set -euo pipefail

# ---------------------------------------------------------------------
# Configuration — paths are relative to this script's own location, so it
# runs correctly regardless of the caller's current working directory
# (important for cron, which invokes scripts with an unpredictable cwd).
# ---------------------------------------------------------------------

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" >/dev/null 2>&1 && pwd)"
APP_ROOT="$(cd -- "${SCRIPT_DIR}/.." >/dev/null 2>&1 && pwd)"
ENV_FILE="${APP_ROOT}/.env"
POD_EVIDENCE_DIR="${APP_ROOT}/storage/pod_evidence"

# Never inside public_html — see this phase's own explicit requirement.
BACKUP_ROOT="${HOME}/backups/pod_automated"
LOCK_FILE="${HOME}/backups/.pod_backup.lock"

SCRIPT_VERSION="6E4-v1"
RUN_DATE="$(date +%Y-%m-%d)"
RUN_TS="$(date +%Y%m%d_%H%M%S)"
OUT_DIR="${BACKUP_ROOT}/${RUN_DATE}"

DB_DUMP_NAME="sadms_db_${RUN_TS}.sql.gz"
EVIDENCE_ARCHIVE_NAME="pod_evidence_${RUN_TS}.tar.gz"
MANIFEST_NAME="manifest_${RUN_TS}.txt"

DB_DUMP_PATH="${OUT_DIR}/${DB_DUMP_NAME}"
EVIDENCE_ARCHIVE_PATH="${OUT_DIR}/${EVIDENCE_ARCHIVE_NAME}"
MANIFEST_PATH="${OUT_DIR}/${MANIFEST_NAME}"

log() {
  # Everything this script ever prints — no secret is ever assembled into
  # a string that could reach this function.
  printf '[%s] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$1"
}

fail() {
  log "FAILED: $1"
  cleanup_current_run
  exit 1
}

# Only ever removes files THIS run created (by exact path), never a prior
# run's artifacts and never storage/pod_evidence itself. Safe to call
# multiple times; safe to call when nothing was created yet.
cleanup_current_run() {
  log "Cleaning up incomplete artifacts from this run only (previous backups are never touched)."
  rm -f -- "${DB_DUMP_PATH}" "${EVIDENCE_ARCHIVE_PATH}" "${MANIFEST_PATH}" "${MYSQL_CREDS_FILE:-}" 2>/dev/null || true
  # An empty date directory this run created (and only if it's now empty)
  # is tidied too, so a failed first-ever run of the day doesn't leave a
  # bare, confusing folder behind.
  if [ -d "${OUT_DIR}" ] && [ -z "$(ls -A "${OUT_DIR}" 2>/dev/null)" ]; then
    rmdir -- "${OUT_DIR}" 2>/dev/null || true
  fi
}

MYSQL_CREDS_FILE=""
cleanup_creds() {
  if [ -n "${MYSQL_CREDS_FILE}" ] && [ -f "${MYSQL_CREDS_FILE}" ]; then
    rm -f -- "${MYSQL_CREDS_FILE}"
  fi
}
trap cleanup_creds EXIT

# ---------------------------------------------------------------------
# Concurrent-run protection — a second cron invocation overlapping a slow
# first one (e.g. a large future evidence archive) must skip, not race.
# ---------------------------------------------------------------------

exec 200>"${LOCK_FILE}"
if ! flock -n 200; then
  log "Another backup run is already in progress (lock held at ${LOCK_FILE}). Exiting without doing anything."
  exit 0
fi

log "Starting POD backup run ${RUN_TS} (script ${SCRIPT_VERSION})"

# ---------------------------------------------------------------------
# Load DB configuration from the application's OWN .env — never a
# hardcoded credential in this script, and never echoed anywhere below.
# ---------------------------------------------------------------------

if [ ! -f "${ENV_FILE}" ]; then
  fail ".env not found at ${ENV_FILE}"
fi

DB_HOST="$(grep -E '^DB_HOST=' "${ENV_FILE}" | head -n1 | cut -d'=' -f2-)"
DB_PORT="$(grep -E '^DB_PORT=' "${ENV_FILE}" | head -n1 | cut -d'=' -f2-)"
DB_NAME="$(grep -E '^DB_NAME=' "${ENV_FILE}" | head -n1 | cut -d'=' -f2-)"
DB_USER="$(grep -E '^DB_USER=' "${ENV_FILE}" | head -n1 | cut -d'=' -f2-)"
DB_PASS="$(grep -E '^DB_PASS=' "${ENV_FILE}" | head -n1 | cut -d'=' -f2-)"

if [ -z "${DB_HOST}" ] || [ -z "${DB_NAME}" ] || [ -z "${DB_USER}" ]; then
  fail "one or more required DB_* values missing from .env"
fi

if [ ! -d "${POD_EVIDENCE_DIR}" ]; then
  fail "evidence directory not found at ${POD_EVIDENCE_DIR}"
fi

mkdir -p -- "${OUT_DIR}"

# A short-lived, tightly-permissioned credentials file — never `-p"$DB_PASS"`
# on the command line, which would sit in `ps aux` output (visible to any
# other user on shared hosting) for the whole duration of the dump. Removed
# unconditionally on exit via the trap above, success or failure alike.
MYSQL_CREDS_FILE="$(mktemp "${HOME}/.pod_backup_creds.XXXXXX")"
chmod 600 -- "${MYSQL_CREDS_FILE}"
{
  echo "[client]"
  echo "host=${DB_HOST}"
  if [ -n "${DB_PORT}" ]; then echo "port=${DB_PORT}"; fi
  echo "user=${DB_USER}"
  echo "password=${DB_PASS}"
} > "${MYSQL_CREDS_FILE}"

# ---------------------------------------------------------------------
# A. Database snapshot — read-only (mysqldump never writes to the source
# database). Every table, not a hand-picked subset — see this file's own
# top-of-file note on why a narrower dump would just be a different
# insufficiency.
# ---------------------------------------------------------------------

log "Dumping database ${DB_NAME}..."
if ! mysqldump --defaults-extra-file="${MYSQL_CREDS_FILE}" \
     --single-transaction --quick --routines --triggers \
     "${DB_NAME}" | gzip -9 > "${DB_DUMP_PATH}"; then
  fail "mysqldump (or the gzip it pipes into) failed"
fi

if [ ! -s "${DB_DUMP_PATH}" ]; then
  fail "database dump is empty"
fi

log "Verifying database dump integrity (gzip -t)..."
if ! gzip -t "${DB_DUMP_PATH}"; then
  fail "database dump failed gzip integrity check"
fi

# ---------------------------------------------------------------------
# B. Private evidence files — read-only tar source; storage/pod_evidence/
# itself is never written to, moved, or deleted by this script.
# ---------------------------------------------------------------------

EVIDENCE_FILE_COUNT="$(find "${POD_EVIDENCE_DIR}" -type f | wc -l | tr -d ' ')"
EVIDENCE_BYTE_COUNT="$(find "${POD_EVIDENCE_DIR}" -type f -exec cat {} + 2>/dev/null | wc -c | tr -d ' ')"

log "Archiving ${EVIDENCE_FILE_COUNT} evidence file(s) (${EVIDENCE_BYTE_COUNT} bytes)..."
if ! tar czf "${EVIDENCE_ARCHIVE_PATH}" -C "${APP_ROOT}" "storage/pod_evidence"; then
  fail "tar of storage/pod_evidence failed"
fi

log "Verifying evidence archive integrity (tar -tzf)..."
if ! tar -tzf "${EVIDENCE_ARCHIVE_PATH}" > /dev/null; then
  fail "evidence archive failed tar integrity check"
fi

ARCHIVED_FILE_COUNT="$(tar -tzf "${EVIDENCE_ARCHIVE_PATH}" | grep -c -v '/$' || true)"
if [ "${ARCHIVED_FILE_COUNT}" != "${EVIDENCE_FILE_COUNT}" ]; then
  fail "archived file count (${ARCHIVED_FILE_COUNT}) does not match source file count (${EVIDENCE_FILE_COUNT})"
fi

# ---------------------------------------------------------------------
# C. Checksums + D. Manifest
# ---------------------------------------------------------------------

log "Computing checksums..."
DB_SHA256="$(sha256sum "${DB_DUMP_PATH}" | awk '{print $1}')"
EVIDENCE_SHA256="$(sha256sum "${EVIDENCE_ARCHIVE_PATH}" | awk '{print $1}')"

if [ -z "${DB_SHA256}" ] || [ -z "${EVIDENCE_SHA256}" ]; then
  fail "checksum computation produced an empty hash"
fi

cat > "${MANIFEST_PATH}" << EOF
# SADMS POD Backup Manifest — Vehicle Planning Phase 6E4
timestamp=${RUN_TS}
hostname=$(hostname 2>/dev/null || echo unknown)
script_version=${SCRIPT_VERSION}
db_backup_filename=${DB_DUMP_NAME}
db_backup_sha256=${DB_SHA256}
evidence_archive_filename=${EVIDENCE_ARCHIVE_NAME}
evidence_archive_sha256=${EVIDENCE_SHA256}
evidence_file_count=${EVIDENCE_FILE_COUNT}
evidence_byte_count=${EVIDENCE_BYTE_COUNT}
status=SUCCESS
EOF

chmod 600 -- "${DB_DUMP_PATH}" "${EVIDENCE_ARCHIVE_PATH}" "${MANIFEST_PATH}"

log "Manifest written to ${MANIFEST_PATH}"
log "POD backup run ${RUN_TS} completed successfully."
log "  DB dump:       ${DB_DUMP_PATH} ($(du -h "${DB_DUMP_PATH}" | cut -f1))"
log "  Evidence tar:  ${EVIDENCE_ARCHIVE_PATH} ($(du -h "${EVIDENCE_ARCHIVE_PATH}" | cut -f1))"

exit 0
