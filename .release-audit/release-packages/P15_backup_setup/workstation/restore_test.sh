#!/usr/bin/env bash
# SADMS backup — monthly restore test, run on a WORKSTATION (never on the hosting account).
#
# Proves that the OFF-SERVER copy can actually be recovered: download -> decrypt -> checksum -> restore -> count.
#   * Configure this workstation's rclone remote from the passwords the owner RECORDED (password manager / sealed
#     paper) — never by copying the server's rclone.conf. A PASS therefore also proves the recorded key works.
#   * The database is restored into a throw-away MariaDB 11.8 container started with `--network none`: it cannot
#     reach the internet, the production database or anyone's e-mail. No application code is run, so nothing in the
#     restored data (orders, phone numbers, e-mail addresses) can trigger a notification.
#   * Downloaded files hold real customer data: keep this workstation's disk encrypted (FileVault/BitLocker). The
#     working folder is deleted at the end (unless --keep).
#
# Needs: bash, rclone (v1.75+), docker, gzip, tar. Works on macOS (bash 3.2) and Linux.
# Usage: restore_test.sh [--remote sadms-crypt:] [--set YYYY-MM-DD] [--skip-uploads] [--keep] [--no-marker]
set -euo pipefail

REMOTE="sadms-crypt:"; SET=""; SKIP_UPLOADS=0; KEEP=0; MARKER=1
MIN_TABLES="${MIN_TABLES:-60}"
IMAGE="${RESTORE_IMAGE:-mariadb:11.8}"
REPORT_DIR="${REPORT_DIR:-$HOME/sadms-restore-reports}"
while [ $# -gt 0 ]; do
  case "$1" in
    --remote) REMOTE="$2"; shift 2;;
    --set) SET="$2"; shift 2;;
    --skip-uploads) SKIP_UPLOADS=1; shift;;
    --keep) KEEP=1; shift;;
    --no-marker) MARKER=0; shift;;
    *) echo "unknown option $1"; exit 2;;
  esac
done

ts="$(date -u +%Y%m%dT%H%M%SZ)"
work="$(mktemp -d "${TMPDIR:-/tmp}/sadms-restore.XXXXXX")"; chmod 700 "$work"
ctr="sadms-restore-test-$ts"
mkdir -p "$REPORT_DIR"; report="$REPORT_DIR/restore_$ts.txt"
cleanup() {
  docker rm -f "$ctr" >/dev/null 2>&1 || true
  if [ "$KEEP" -eq 0 ]; then rm -rf "$work"; else echo "kept working folder: $work"; fi
}
trap cleanup EXIT
say() { printf '%s\n' "$*" | tee -a "$report"; }
fail() { say "RESULT: FAIL — $*"; exit 1; }
sha() { if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1" | cut -d' ' -f1; else shasum -a 256 "$1" | cut -d' ' -f1; fi; }
kv() { grep "^$1=" "$2" | head -1 | cut -d= -f2-; }

say "SADMS off-server restore test $ts"
say "remote: $REMOTE   image: $IMAGE   host: $(hostname)"

# 1. pick the set -------------------------------------------------------------------------------------------------
if [ -z "$SET" ]; then
  SET="$(rclone lsf --dirs-only "${REMOTE}daily/" 2>/dev/null | tr -d '/' | grep -E '^20[0-9]{2}-[0-9]{2}-[0-9]{2}$' | sort | tail -1)" || SET=""
fi
[ -n "$SET" ] || fail "no daily sets readable on the remote — wrong encryption passwords, wrong remote/folder, or no uploads yet"
say "set: daily/$SET"

# 2. download + decrypt (rclone crypt authenticates every block; a wrong key or altered file fails here) ------------
rclone copy "${REMOTE}daily/$SET" "$work/set" || fail "download/decryption failed"

# 3. checksums against every manifest in the set --------------------------------------------------------------------
latest_db=""; n=0
for m in "$work"/set/manifest_*.txt; do
  [ -f "$m" ] || continue; n=$((n + 1))
  [ "$(kv status "$m")" = "SUCCESS" ] || fail "$(basename "$m") is not status=SUCCESS"
  for key in db_backup evidence_archive; do
    f="$(kv "${key}_filename" "$m")"; h="$(kv "${key}_sha256" "$m")"
    [ -f "$work/set/$f" ] || fail "missing $f"
    [ "$(sha "$work/set/$f")" = "$h" ] || fail "checksum mismatch for $f"
    gzip -t "$work/set/$f" || fail "$f fails gzip -t"
  done
  ev="$(kv evidence_archive_filename "$m")"; evn="$(kv evidence_file_count "$m")"
  got="$(tar -tzf "$work/set/$ev" | grep -vc '/$' || true)"
  [ -z "$evn" ] || [ "$got" -eq "$evn" ] || fail "$ev lists $got files, manifest says $evn"
  latest_db="$(kv db_backup_filename "$m")"
done
[ "$n" -gt 0 ] || fail "no manifest in the set"
say "checksums: OK for $n manifest(s); delivery-proof archive file counts match"

# 4. restore into an isolated, network-less database --------------------------------------------------------------
docker run -d --name "$ctr" --network none -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 "$IMAGE" >/dev/null
# The image first runs a temporary init server (no networking), then restarts the real one. Wait for the REAL one
# (its "Version: ... port: 3306" line; the temporary server reports port: 0) — a plain ping can succeed against the temporary server and the restart
# would then cut the restore off.
ready=0
for i in $(seq 1 120); do
  if docker logs "$ctr" 2>&1 | grep -qE "^Version: .*port: 3306 "; then ready=1; break; fi
  sleep 1
done
[ "$ready" -eq 1 ] || fail "restore database did not start"
docker exec "$ctr" mariadb -uroot -e "CREATE DATABASE restore_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" || fail "cannot create restore database"
gzip -dc "$work/set/$latest_db" | docker exec -i "$ctr" mariadb -uroot restore_test || fail "database restore failed"
q() { docker exec "$ctr" mariadb -uroot -N restore_test -e "$1"; }
want_tables="$(gzip -dc "$work/set/$latest_db" | grep -c '^CREATE TABLE' || true)"
tables="$(q "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='restore_test' AND table_type='BASE TABLE'")" || fail "cannot query the restored database"
[ "$tables" -eq "$want_tables" ] || fail "$tables tables restored, the dump defines $want_tables"
[ "$tables" -ge "$MIN_TABLES" ] || fail "only $tables tables (expected at least $MIN_TABLES)"
say "database: restored $latest_db — $tables tables (= tables defined in the dump)"
for t in orders order_items invoices payments delivery_events schema_migrations retailers; do
  if [ "$(q "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='restore_test' AND table_name='$t'")" = 1 ]; then
    c="$(q "SELECT COUNT(*) FROM \`$t\`")" || fail "cannot count $t"; say "  $t: $c rows"
  else
    say "  $t: (table not in this dump)"
  fi
done

# 5. uploads mirror -------------------------------------------------------------------------------------------------
if [ "$SKIP_UPLOADS" -eq 0 ]; then
  # control/uploads_state_latest.json = path+size listing of the mirror as last VERIFIED by the server
  rclone copyto "${REMOTE}control/uploads_state_latest.json" "$work/uploads_state.json" || fail "no uploads state file on the remote"
  st="$(tr -d ' \n' < "$work/uploads_state.json")"
  want_date="$(printf '%s' "$st" | sed -E 's/.*"date":"([^"]*)".*/\1/')"
  want_count="$(printf '%s' "$st" | sed -E 's/.*"count":([0-9]+).*/\1/')"
  want_sha="$(printf '%s' "$st" | sed -E 's/.*"listing_sha256":"([0-9a-f]+)".*/\1/')"
  rclone copy "${REMOTE}uploads/current" "$work/uploads" || fail "uploads download/decryption failed"
  got_listing="$(rclone lsf -R --files-only --format sp "$work/uploads" | LC_ALL=C sort)"
  got_count="$(printf '%s\n' "$got_listing" | grep -c . || true)"
  got_sha="$(printf '%s\n' "$got_listing" > "$work/listing.txt"; sha "$work/listing.txt")"
  say "uploads: $got_count files restored; verified state of $want_date records $want_count"
  [ "$got_sha" = "$want_sha" ] || fail "restored uploads differ from the last verified mirror (file list or sizes)"
  say "uploads: every path and size matches the last verified mirror"
  # content: every SHA-256 the server recorded for files it verified against the encrypted copy must match the
  # decrypted download byte-for-byte
  rclone copyto "${REMOTE}control/uploads_sha256_latest.txt" "$work/uploads_sha256.txt" || fail "no uploads content manifest on the remote"
  want_hashed="$(grep -c . "$work/uploads_sha256.txt" || true)"
  if command -v sha256sum >/dev/null 2>&1; then chk() { sha256sum -c "$@"; }; else chk() { shasum -a 256 -c "$@"; }; fi
  if ! (cd "$work/uploads" && chk --status "$work/uploads_sha256.txt"); then
    { (cd "$work/uploads" && chk "$work/uploads_sha256.txt" 2>&1 | grep -v ': OK$' | head -20) || true; } | tee -a "$report"
    fail "photo contents differ from the checksums recorded at verification"
  fi
  say "uploads: content SHA-256 verified for $want_hashed of $got_count files (the rest changed during that sync and are verified next run)"
  [ "$want_hashed" -gt 0 ] || [ "$got_count" -eq 0 ] || fail "no photo content was checksum-verified"
fi

say "RESULT: PASS"
if [ "$MARKER" -eq 1 ]; then
  printf 'date=%s\nset=%s\ntables=%s\nuploads_checked=%s\nreport=%s\nresult=PASS\n' \
    "$(date -u +%F)" "$SET" "$tables" "$([ "$SKIP_UPLOADS" -eq 0 ] && echo yes || echo no)" "restore_$ts" > "$work/restore_ok.txt"
  rclone copyto "$work/restore_ok.txt" "${REMOTE}control/restore_ok.txt"
  say "recorded control/restore_ok.txt on the remote (dates and counts only — no customer data)"
fi
say ""
say "If this is the FIRST passing test (with uploads checked), pruning may be enabled on the server with:"
say "  echo 'restore_$ts PASS set=$SET' > ~/sadms-backup/etc/PRUNE_ENABLED && chmod 600 ~/sadms-backup/etc/PRUNE_ENABLED"
say "report: $report"
