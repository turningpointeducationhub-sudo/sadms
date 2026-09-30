#!/usr/bin/env bash
# SADMS backup — SYNTHETIC self-test: can an older restore point recover a photo that was later replaced or deleted?
#
# Never touches the live uploads or any real backup. Creates two synthetic "photos" (random bytes with a marker) under
# $SB_HOME/selftest/<id>/photos — outside every website — and mirrors them through the PRODUCTION code path
# (offsite_sync.sh --uploads-only) to its own remote area REMOTE/selftest/<id>/uploads. Then it REPLACES fixture A and
# DELETES fixture B, mirrors again, and checks on the remote (decrypting):
#   current/  holds only A's new version;      versions/<today>/  holds A's original bytes and B.
# Expected SHA-256 values go to REMOTE/control/selftest_expected_latest.txt for the independent workstation check
# (workstation/version_recovery_test.sh). Nothing is deleted from the remote: every run uses a new <id>.

SB_BIN="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=common.sh
. "$SB_BIN/common.sh"

id="st$(date -u +%Y%m%dT%H%M%SZ)"
ST="$SB_HOME/selftest/$id/photos"; mkdir -p "$ST/2026/09"
PFX="selftest/$id/uploads"
h() { sha256sum "$1" | cut -d' ' -f1; }
remote_h() { rc cat "$REMOTE/$1" | sha256sum | cut -d' ' -f1; }

{ printf 'SADMS SYNTHETIC TEST FIXTURE %s A version-1\n' "$id"; head -c 65536 /dev/urandom; } > "$ST/2026/09/fixture_A.jpg"
{ printf 'SADMS SYNTHETIC TEST FIXTURE %s B\n' "$id"; head -c 32768 /dev/urandom; } > "$ST/2026/09/fixture_B.jpg"
a1=$(h "$ST/2026/09/fixture_A.jpg"); b=$(h "$ST/2026/09/fixture_B.jpg")
log "selftest $id: restore point 1 — mirror A(v1) and B"
SB_UPLOADS_DIR="$ST" SB_UPLOADS_PREFIX="$PFX" "$SB_BIN/offsite_sync.sh" --uploads-only || die "first mirror run failed"

sleep 2
{ printf 'SADMS SYNTHETIC TEST FIXTURE %s A version-2\n' "$id"; head -c 40000 /dev/urandom; } > "$ST/2026/09/fixture_A.jpg"
rm -f -- "$ST/2026/09/fixture_B.jpg"
a2=$(h "$ST/2026/09/fixture_A.jpg")
log "selftest $id: replace A, delete B, mirror again"
SB_UPLOADS_DIR="$ST" SB_UPLOADS_PREFIX="$PFX" "$SB_BIN/offsite_sync.sh" --uploads-only || die "second mirror run failed"

fails=0
[ "$(remote_h "$PFX/current/2026/09/fixture_A.jpg")" = "$a2" ] && log "ok: current A = version 2" || { log "FAIL: current A is not version 2"; fails=$((fails+1)); }
if rc lsf "$REMOTE/$PFX/current/2026/09/" | grep -qx 'fixture_B.jpg'; then log "FAIL: deleted B still in current"; fails=$((fails+1)); else log "ok: B no longer in current"; fi
[ "$(remote_h "$PFX/versions/$TODAY/2026/09/fixture_A.jpg")" = "$a1" ] && log "ok: older restore point has A version 1 (sha256 match)" || { log "FAIL: A version 1 not recoverable"; fails=$((fails+1)); }
[ "$(remote_h "$PFX/versions/$TODAY/2026/09/fixture_B.jpg")" = "$b" ] && log "ok: older restore point has deleted B (sha256 match)" || { log "FAIL: deleted B not recoverable"; fails=$((fails+1)); }

printf 'id=%s\ndate=%s\nprefix=%s\nA_v1=%s\nA_v2=%s\nB=%s\nserver_result=%s\n' "$id" "$TODAY" "$PFX" "$a1" "$a2" "$b" \
  "$([ "$fails" -eq 0 ] && echo PASS || echo FAIL)" > "$STATE/selftest_expected_latest.txt"
rc copyto "$STATE/selftest_expected_latest.txt" "$REMOTE/control/selftest_expected_latest.txt"
rm -rf -- "$SB_HOME/selftest/$id"   # local synthetic files only
[ "$fails" -eq 0 ] || die "selftest $id: $fails check(s) failed"
log "selftest $id: PASS — confirm independently with workstation/version_recovery_test.sh"
