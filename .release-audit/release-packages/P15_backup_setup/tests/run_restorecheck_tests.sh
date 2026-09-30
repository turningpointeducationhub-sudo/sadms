#!/bin/bash
# Tests for workstation/restore_check.sh, driven through a real pseudo-terminal with expect (as the owner would type).
# Stand-ins: a local folder as "Drive" holding real rclone-crypt data, a canned browser approval, and a stub in place
# of restore_test.sh that proves the environment-only remote decrypts. No browser, no Google, no SSH, no Docker.
# Usage: run_restorecheck_tests.sh <mac-rclone>
set -uo pipefail
RCL="$1"; PKG="$(cd -- "$(dirname -- "$0")/.." && pwd)"; RC="$PKG/workstation/restore_check.sh"
W="${KEEP_DIR:-$(mktemp -d)}"; [ -n "${KEEP_DIR:-}" ] || trap 'rm -rf "$W"' EXIT
pass=0; fail=0
check() { if eval "$2"; then echo "PASS: $1"; pass=$((pass + 1)); else echo "FAIL: $1"; fail=$((fail + 1)); fi; }

OPW1='Tq7#vLm2$wXz9!pRk4&nB8e'
OPW2='Hs3@yGd6^cJf1*uWa5%mQ0t'
BAD1='Zz9#oldPair$Aa1!Bb2&Cc3'
CID='123456789012-abcdefghijklmnopqrstuvwxyz012345.apps.googleusercontent.com'
CSEC='GOCSPX-TestSecretValue-0123456789abcd'
TOKJSON='{"access_token":"ya29.TESTACCESS","token_type":"Bearer","refresh_token":"1//TESTREFRESH","expiry":"2026-09-28T10:00:00Z"}'
blob=$(/usr/bin/python3 -c 'import json,base64,sys; print(base64.b64encode(json.dumps({"token": sys.argv[1]}).encode()).decode().rstrip("="))' "$TOKJSON")
printf 'Paste the following into your remote machine --->\n%s\n<---End paste\n' "$blob" > "$W/auth.txt"

# The "Drive": data encrypted with the owner's passwords, as the server writes it.
mkdir -p "$W/drive"
printf '[g]\ntype = local\n[c]\ntype = crypt\nremote = g:%s/SADMS-backups\nfilename_encryption = standard\ndirectory_name_encryption = true\npassword = %s\npassword2 = %s\n' \
  "$W/drive" "$(printf '%s\n' "$OPW1" | "$RCL" obscure -)" "$(printf '%s\n' "$OPW2" | "$RCL" obscure -)" > "$W/srv.conf"
printf 'SADMS backup connection test abc123\n' | RCLONE_CONFIG="$W/srv.conf" "$RCL" rcat c:control/connection_test.txt
printf 'restored-db-marker\n' | RCLONE_CONFIG="$W/srv.conf" "$RCL" rcat c:daily/2026-09-27/db.sql

# Stub restore test: must decrypt through the environment-only remote it is given; records what it saw.
cat > "$W/stub_restore.sh" <<EOF
#!/bin/bash
[ "\$1" = --remote ] || exit 9
echo "stub: remote \$2"
rclone cat "\${2}daily/2026-09-27/db.sql" | grep -q restored-db-marker || { echo "RESULT: FAIL — stub could not decrypt"; exit 1; }
printf '%s\n' "\$RCLONE_CONFIG" > "$W/stub_seen_config"
env | grep -c '^RCLONE_CONFIG_SADMSCRYPT_PASSWORD' > "$W/stub_seen_env"
echo "RESULT: PASS"
EOF

cat > "$W/stub_version.sh" <<EOF
#!/bin/bash
rclone cat "\${2}daily/2026-09-27/db.sql" | grep -q restored-db-marker && { echo "RESULT: PASS"; exit 0; }
echo "RESULT: FAIL (version stub)"; exit 1
EOF

run() { # label mode(good|wrong|same|short) [stub-rc-file]
  SADMS_RESTORECHECK_TEST=1 SADMS_VERSION_TEST="${VSTUB:-$W/stub_version.sh}" SADMS_RCLONE="$RCL" SADMS_RESTORE_TEST="$W/stub_restore.sh" SADMS_TEST_AUTH_OUTPUT="$W/auth.txt" \
  SADMS_TEST_DRIVE_LOCAL="$W/drive" TMPDIR="$W/tmp/" RCS="$RC" CID="$CID" CSEC="$CSEC" MODE="$2" \
  P1="$OPW1" P2="$OPW2" B1="$BAD1" expect -c '
    set timeout 60
    log_file -noappend '"$W/$1.log"'
    spawn bash $env(RCS)
    expect "Paste the Client ID:"; send -- "$env(CID)\r"
    expect "Paste the Client secret:"; send -- "$env(CSEC)\r"
    switch $env(MODE) {
      same  { foreach i {1 2 3} { expect "Paste encryption password 1:"; send -- "$env(P1)\r"; expect "Paste encryption password 2:"; send -- "$env(P1)\r" }; expect eof; exit 0 }
      short { foreach i {1 2 3} { expect "Paste encryption password 1:"; send -- "short\r"; expect "Paste encryption password 2:"; send -- "tiny\r" }; expect eof; exit 0 }
      wrong { expect "Paste encryption password 1:"; send -- "$env(B1)\r"; expect "Paste encryption password 2:"; send -- "$env(P2)\r" }
      good  { expect "Paste encryption password 1:"; send -- "$env(P1)\r"; expect "Paste encryption password 2:"; send -- "$env(P2)\r" }
    }
    expect "Press Enter to open the browser"; send -- "$env(P1)\r"
    expect eof' > /dev/null 2>&1
}
mkdir -p "$W/tmp"

# R1 correct passwords -> key check OK, restore runs through the env-only remote, PASSED
run r1 good
check "R1 recorded passwords open the backup; restore + older-photo steps run and pass" "grep -q 'open the encrypted backup: OK' $W/r1.log && grep -q 'stub: remote sadmscrypt:' $W/r1.log && grep -q 'Checking older-photo recovery' $W/r1.log && [ \$(grep -c 'RESULT: PASS' $W/r1.log) = 2 ] && grep -q 'Recovery check PASSED' $W/r1.log"
check "R1 passwords never on screen (incl. an accidental paste at the Enter pause)" "! grep -qF \"\$OPW1\" $W/r1.log && ! grep -qF \"\$OPW2\" $W/r1.log"
check "R1 client secret and token never on screen" "! grep -q 'GOCSPX' $W/r1.log && ! grep -q 'TESTACCESS' $W/r1.log && ! grep -q 'TESTREFRESH' $W/r1.log"
check "R1 restore used an isolated, empty config (not ~/.config/rclone); passwords only in env" "grep -q 'sadms-restorecheck' $W/stub_seen_config && [ \"\$(cat $W/stub_seen_env)\" = 2 ]"
check "R1 nothing left on disk afterwards (work folder removed)" "[ -z \"\$(ls -A $W/tmp)\" ]"
check "R1 reminds the owner that cleanup stays off" "grep -q 'Do NOT create the PRUNE_ENABLED file' $W/r1.log"

# R1b older-photo check missing/failing makes the whole check fail
VSTUB="$W/missing_version_test.sh" run r1b good
check "R1b missing/failed older-photo check -> overall NOT passed" "grep -q 'stub: remote sadmscrypt:' $W/r1b.log && grep -q 'version_recovery_test.sh not found' $W/r1b.log && grep -q 'did NOT pass' $W/r1b.log && ! grep -q 'Recovery check PASSED' $W/r1b.log"

# R2 wrong password (an old pair) -> stops before the restore; nothing shown
rm -f "$W/stub_seen_config"; run r2 wrong
check "R2 wrong password stops before any restore" "grep -q 'did not open the backup' $W/r2.log && [ ! -e $W/stub_seen_config ] && ! grep -q PASSED $W/r2.log"
check "R2 wrong/right passwords never on screen" "! grep -qF \"\$BAD1\" $W/r2.log && ! grep -qF \"\$OPW2\" $W/r2.log"

# R3 identical or short pastes are refused
run r3 same
check "R3 identical passwords refused after 3 tries" "grep -q 'both pastes are the same' $W/r3.log && grep -q 'not accepted after 3 tries' $W/r3.log && ! grep -qF \"\$OPW1\" $W/r3.log"
run r4 short
check "R4 short pastes refused; not echoed" "grep -q 'shorter than 20 characters' $W/r4.log && ! grep -q 'short' <(grep -v 'shorter than' $W/r4.log) && ! grep -q 'tiny' $W/r4.log"
check "R2-R4 nothing left on disk" "[ -z \"\$(ls -A $W/tmp)\" ]"

echo; echo "$pass passed, $fail failed"; [ "$fail" -eq 0 ]
