#!/usr/bin/env bash
# SADMS backup — independent WORKSTATION check of the synthetic version self-test (selftest_versions.sh on the server).
# Downloads and decrypts the older restore point and the current mirror of the self-test area, and compares SHA-256
# with the values recorded when the synthetic fixtures were created:
#   versions/<date>/fixture_A.jpg == A version 1 (later replaced)   versions/<date>/fixture_B.jpg == B (later deleted)
#   current/fixture_A.jpg == A version 2                            current/ has no fixture_B.jpg
# Synthetic data only. Usage: version_recovery_test.sh [--remote sadms-crypt:]
set -euo pipefail
REMOTE="sadms-crypt:"; [ "${1:-}" = "--remote" ] && REMOTE="$2"
work="$(mktemp -d "${TMPDIR:-/tmp}/sadms-vtest.XXXXXX")"; trap 'rm -rf "$work"' EXIT
sha() { if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1" | cut -d' ' -f1; else shasum -a 256 "$1" | cut -d' ' -f1; fi; }
kv() { grep "^$1=" "$work/expected.txt" | cut -d= -f2-; }
fails=0
ok() { echo "ok: $*"; }; bad() { echo "FAIL: $*"; fails=$((fails + 1)); }

rclone copyto "${REMOTE}control/selftest_expected_latest.txt" "$work/expected.txt" || { echo "RESULT: FAIL — no self-test record on the remote"; exit 1; }
id=$(kv id); d=$(kv date); pfx=$(kv prefix)
echo "self-test $id (restore point of $d)"
rclone copy "${REMOTE}$pfx/versions/$d" "$work/older" || bad "older restore point not downloadable"
rclone copy "${REMOTE}$pfx/current" "$work/current" || bad "current mirror not downloadable"
[ -f "$work/older/2026/09/fixture_A.jpg" ] && [ "$(sha "$work/older/2026/09/fixture_A.jpg")" = "$(kv A_v1)" ] \
  && ok "replaced photo recovered from the older restore point — sha256 $(kv A_v1 | cut -c1-16)… matches version 1" || bad "replaced photo (A v1) not recovered intact"
[ -f "$work/older/2026/09/fixture_B.jpg" ] && [ "$(sha "$work/older/2026/09/fixture_B.jpg")" = "$(kv B)" ] \
  && ok "deleted photo recovered from the older restore point — sha256 $(kv B | cut -c1-16)… matches" || bad "deleted photo (B) not recovered intact"
[ "$(sha "$work/current/2026/09/fixture_A.jpg")" = "$(kv A_v2)" ] && ok "current mirror holds the replacement (version 2)" || bad "current A is not version 2"
[ ! -e "$work/current/2026/09/fixture_B.jpg" ] && ok "deleted photo is absent from the current mirror" || bad "deleted photo still in current"
[ "$fails" -eq 0 ] && echo "RESULT: PASS" || { echo "RESULT: FAIL ($fails)"; exit 1; }
