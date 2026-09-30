#!/usr/bin/env bash
# P15 workstation restore-test tests. Run on the workstation (macOS here) AFTER run_server_tests.sh, which leaves the
# stand-in "Drive" in <work>/remote. Usage: run_workstation_tests.sh <work-dir> <rclone-binary-dir>
# The workstation config is built from the RECORDED test passwords (not copied from the server config).
set -uo pipefail
WK="$1"; export PATH="$2:$PATH"
PKG="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
RT="$PKG/workstation/restore_test.sh"
export MIN_TABLES=38 REPORT_DIR="$WK/reports"
pass=0; fail=0
check() { if eval "$2"; then echo "PASS: $1"; pass=$((pass + 1)); else echo "FAIL: $1"; fail=$((fail + 1)); fi; }
mkconf() { # file pw1 pw2
  cat > "$1" <<EOF
[gdrive]
type = local

[sadms-crypt]
type = crypt
remote = gdrive:$WK/remote/SADMS-backups
filename_encryption = standard
directory_name_encryption = true
password = $(rclone obscure "$2")
password2 = $(rclone obscure "$3")
EOF
  chmod 600 "$1"
}
mkconf "$WK/ws_good.conf" 'recorded-test-password-1' 'recorded-test-password-2'
mkconf "$WK/ws_wrong.conf" 'recorded-test-password-1' 'mistyped-salt'

# W1 full restore from the off-site copy
RCLONE_CONFIG="$WK/ws_good.conf" bash "$RT" > "$WK/w1.log" 2>&1; c=$?
check "W1 restore test passes (download, decrypt, checksums, DB restore, uploads listing)" "[ $c -eq 0 ] && grep -q 'RESULT: PASS' $WK/w1.log && grep -q 'every path and size matches' $WK/w1.log"
check "W1 photo contents verified by SHA-256 (all 120)" "grep -q 'content SHA-256 verified for 120 of 120' $WK/w1.log"
check "W1 restore marker written with dates/counts only" "RCLONE_CONFIG=$WK/ws_good.conf rclone cat sadms-crypt:control/restore_ok.txt | grep -q '^result=PASS'"
check "W1 no container or working folder left behind" "[ \$(docker ps -a --format '{{.Names}}' | grep -c sadms-restore-test) -eq 0 ] && ! ls -d \${TMPDIR:-/tmp}/sadms-restore.* >/dev/null 2>&1"
check "W1 database container is network-less" "grep -q -- '--network none' $RT"

# W2 wrong recorded password -> cannot read the copy, and no PASS marker is written
before=$(RCLONE_CONFIG="$WK/ws_good.conf" rclone cat sadms-crypt:control/restore_ok.txt | grep '^report=')
RCLONE_CONFIG="$WK/ws_wrong.conf" bash "$RT" --skip-uploads > "$WK/w2.log" 2>&1; c=$?
after=$(RCLONE_CONFIG="$WK/ws_good.conf" rclone cat sadms-crypt:control/restore_ok.txt | grep '^report=')
check "W2 wrong key fails (nothing readable)" "[ $c -ne 0 ] && grep -q 'RESULT: FAIL' $WK/w2.log"
check "W2 failed test does not overwrite the PASS marker" "[ \"$before\" = \"$after\" ]"

# W3 tampered encrypted file in a set -> rejected by crypt authentication or checksum
enc=$(RCLONE_CONFIG="$WK/ws_good.conf" rclone backend encode sadms-crypt: daily/2026-11-14)
victim=$(find "$WK/remote/SADMS-backups/$enc" -type f -size +2k | head -1)
printf 'XXXX' | dd of="$victim" bs=1 seek=200 conv=notrunc 2>/dev/null
RCLONE_CONFIG="$WK/ws_good.conf" bash "$RT" --set 2026-11-14 --skip-uploads --no-marker > "$WK/w3.log" 2>&1; c=$?
check "W3 tampered off-site file is detected" "[ $c -ne 0 ] && grep -q 'RESULT: FAIL' $WK/w3.log"

# W4 a photo whose bytes differ from the recorded checksum is caught (manifest altered to simulate silent corruption)
RCLONE_CONFIG="$WK/ws_good.conf" rclone copyto sadms-crypt:control/uploads_sha256_latest.txt "$WK/m_orig.txt"
awk 'NR==1 {$1="0000000000000000000000000000000000000000000000000000000000000000"} {print $1"  "$2}' "$WK/m_orig.txt" > "$WK/m_bad.txt"
RCLONE_CONFIG="$WK/ws_good.conf" rclone copyto "$WK/m_bad.txt" sadms-crypt:control/uploads_sha256_latest.txt
RCLONE_CONFIG="$WK/ws_good.conf" bash "$RT" --no-marker > "$WK/w4.log" 2>&1; c=$?
RCLONE_CONFIG="$WK/ws_good.conf" rclone copyto "$WK/m_orig.txt" sadms-crypt:control/uploads_sha256_latest.txt
check "W4 content mismatch detected (FAIL naming the photo)" "[ $c -ne 0 ] && grep -q 'photo contents differ' $WK/w4.log && grep -q 'FAILED' $WK/w4.log"

# W5 independent recovery of the replaced and the deleted synthetic photo from the older restore point
RCLONE_CONFIG="$WK/ws_good.conf" bash "$PKG/workstation/version_recovery_test.sh" > "$WK/w5.log" 2>&1; c=$?
check "W5 older restore point recovers replaced + deleted photo (sha256), current holds replacement only" "[ $c -eq 0 ] && grep -q 'RESULT: PASS' $WK/w5.log && [ \$(grep -c '^ok:' $WK/w5.log) -eq 4 ]"

echo; echo "$pass passed, $fail failed"; [ "$fail" -eq 0 ]
