#!/bin/bash
# Tests for workstation/connect_backup_drive.sh, driven through a real pseudo-terminal with expect (as the owner would
# type). Stand-ins: a local "server" home and a local folder as "Drive"; no browser, no Google, no SSH.
# Usage: run_connect_tests.sh <mac-rclone>
# The owner creates both encryption passwords in a password manager; tests assert they are never shown or echoed.
set -uo pipefail
RCL="$1"; PKG="$(cd -- "$(dirname -- "$0")/.." && pwd)"; CS="$PKG/workstation/connect_backup_drive.sh"
W="${KEEP_DIR:-$(mktemp -d)}"; [ -n "${KEEP_DIR:-}" ] || trap 'rm -rf "$W"' EXIT   # KEEP_DIR keeps transcripts for inspection
pass=0; fail=0
check() { if eval "$2"; then echo "PASS: $1"; pass=$((pass + 1)); else echo "FAIL: $1"; fail=$((fail + 1)); fi; }

TOKJSON='{"access_token":"ya29.TESTACCESS","token_type":"Bearer","refresh_token":"1//TESTREFRESH","expiry":"2026-09-28T10:00:00Z"}'
blob=$(/usr/bin/python3 -c 'import json,base64,sys; print(base64.b64encode(json.dumps({"token": sys.argv[1]}).encode()).decode().rstrip("="))' "$TOKJSON")
printf 'Paste the following into your remote machine --->\n%s\n<---End paste\n' "$blob" > "$W/auth.txt"
CID='123456789012-abcdefghijklmnopqrstuvwxyz012345.apps.googleusercontent.com'
CSEC='GOCSPX-TestSecretValue-0123456789abcd'

newsrv() { rm -rf "$W/srv" "$W/drive"; mkdir -p "$W/srv/sadms-backup/bin" "$W/srv/sadms-backup/etc" "$W/drive"; ln -s "$RCL" "$W/srv/sadms-backup/bin/rclone"; }
# Owner-created passwords (stand-ins for password-manager output, incl. symbols); the script must never print them.
OPW1='Tq7#vLm2$wXz9!pRk4&nB8e'
OPW2='Hs3@yGd6^cJf1*uWa5%mQ0t'
run() { # label local(1|0) pw-mode(good|mismatch|short|same) — optional env: AUTH_OUT AUTH_RC AUTH_ERR PASTE_CID PASTE_CSEC
  SADMS_CONNECT_TEST=1 SADMS_RCLONE="$RCL" SADMS_TEST_SERVER_HOME="$W/srv" SADMS_TEST_AUTH_OUTPUT="${AUTH_OUT:-$W/auth.txt}" \
  SADMS_TEST_AUTH_RC="${AUTH_RC:-0}" SADMS_TEST_AUTH_STDERR="${AUTH_ERR:-}" \
  SADMS_TEST_DRIVE_LOCAL="$([ "$2" = 1 ] && echo "$W/drive")" CS="$CS" CID="${PASTE_CID:-$CID}" CSEC="${PASTE_CSEC:-$CSEC}" PWMODE="$3" \
  P1="$OPW1" P2="$OPW2" expect -c '
    set timeout 60
    log_file -noappend '"$W/$1.log"'
    spawn bash $env(CS)
    expect {
      "Paste the Client ID:" { send -- "$env(CID)\r" }
      "STOPPED" { expect eof; exit 3 }
    }
    expect "Paste the Client secret:"; send -- "$env(CSEC)\r"
    expect "When both entries are saved, press Enter"
    send -- "$env(P1)\r"
    switch $env(PWMODE) {
      mismatch {
        foreach i {1 2 3} {
          expect "Paste encryption password 1:"; send -- "$env(P1)\r"
          expect "password 1 again to confirm:"; send -- "$env(P1)x\r"
        }
        expect eof; exit 0
      }
      short {
        foreach i {1 2 3} { expect "Paste encryption password 1:"; send -- "short$i\r" }
        expect eof; exit 0
      }
      same {
        expect "Paste encryption password 1:"; send -- "$env(P1)\r"
        expect "password 1 again to confirm:"; send -- "$env(P1)\r"
        foreach i {1 2 3} {
          expect "Paste encryption password 2:"; send -- "$env(P1)\r"
          expect "password 2 again to confirm:"; send -- "$env(P1)\r"
        }
        expect eof; exit 0
      }
    }
    expect "Paste encryption password 1:"; send -- " $env(P1)\r"
    expect "Paste encryption password 1:"; send -- "$env(P1)\r"
    expect "password 1 again to confirm:"; send -- "$env(P1)\r"
    expect "Paste encryption password 2:"; send -- "$env(P2)\r"
    expect "password 2 again to confirm:"; send -- "$env(P2)\r"
    expect {
      "Press Enter to open the browser" { send "\r" }
      "STOPPED" { expect eof; exit 4 }
    }
    expect eof' > /dev/null 2>&1
}

# C1 full guided flow against the stand-in Drive
newsrv; run c1 1 good
conf="$W/srv/sadms-backup/etc/rclone.conf"
check "C1 flow ends CONNECTED (write+read-back, encrypted names, deletion disabled)" "grep -q 'RESULT: CONNECTED' $W/c1.log && grep -q 'encrypted write + read back: OK' $W/c1.log && grep -q 'names stored at Google are encrypted: OK' $W/c1.log && grep -q 'deletion: disabled' $W/c1.log"
check "C1 server config written with mode 600" "[ \"\$(stat -f %Lp $conf)\" = 600 ]"
p1=$OPW1; p2=$OPW2
check "C1 passwords stored only obscured, and they decode to exactly the owner's passwords" "! grep -qF \"\$p1\" $conf && ! grep -qF \"\$p2\" $conf && [ \"\$($RCL reveal \$(awk -F' = ' '/^password = /{print \$2}' $conf))\" = \"\$p1\" ] && [ \"\$($RCL reveal \$(awk -F' = ' '/^password2 = /{print \$2}' $conf))\" = \"\$p2\" ]"
check "C1 client secret and token never printed in the terminal" "! grep -q 'GOCSPX' $W/c1.log && ! grep -q 'TESTREFRESH' $W/c1.log && ! grep -q 'TESTACCESS' $W/c1.log"
check "C1 owner's passwords NEVER appear on screen (not echoed, not displayed; incl. a paste at the Enter pause)" "! grep -qF \"\$p1\" $W/c1.log && ! grep -qF \"\$p2\" $W/c1.log"
check "C1 nothing generated or displayed: no password display lines, a leading-space paste is refused" "! grep -qE 'encryption password [12]: +[A-Za-z0-9]' $W/c1.log && grep -q 'starts or ends with a space' $W/c1.log && grep -q 'password 1: accepted' $W/c1.log && grep -q 'password 2: accepted' $W/c1.log"
check "C1 passwords are asked before the browser step" "awk '/password 2: accepted/{a=NR} /Press Enter to open the browser/{b=NR} END{exit !(a && b && a<b)}' $W/c1.log"
check "C1 a second machine configured from the SAVED passwords reads the data (key recovery)" "printf '[g]\ntype = local\n[c]\ntype = crypt\nremote = g:$W/drive/SADMS-backups\nfilename_encryption = standard\ndirectory_name_encryption = true\npassword = %s\npassword2 = %s\n' \$(printf '%s\n' \"\$p1\" | $RCL obscure -) \$(printf '%s\n' \"\$p2\" | $RCL obscure -) > $W/ws.conf && RCLONE_CONFIG=$W/ws.conf $RCL cat c:control/connection_test.txt | grep -q 'SADMS backup connection test'"

# C2 existing configuration is detected and left untouched
h0=$(shasum -a 256 "$conf" | cut -d' ' -f1); run c2 1 good
check "C2 re-run stops before any prompt when a connection exists; config unchanged" "grep -q 'already exists on the server. Nothing was changed' $W/c2.log && ! grep -q 'Client ID:' $W/c2.log && [ \"\$(shasum -a 256 $conf | cut -d' ' -f1)\" = \"$h0\" ]"

# C3 passwords not entered correctly -> stop before the browser step; nothing written; nothing shown
newsrv; run c3 1 mismatch
check "C3 three mismatched confirmations stop the setup before the browser; nothing written" "grep -q 'the two pastes differ' $W/c3.log && grep -q 'password 1 was not accepted after 3 tries' $W/c3.log && ! grep -q 'open the browser' $W/c3.log && [ ! -e $W/srv/sadms-backup/etc/rclone.conf ] && ! grep -qF \"\$OPW1\" $W/c3.log"
newsrv; run c3s 1 short
check "C3 short passwords refused (min 20); nothing written" "grep -q 'shorter than 20 characters' $W/c3s.log && grep -q 'not accepted after 3 tries' $W/c3s.log && [ ! -e $W/srv/sadms-backup/etc/rclone.conf ] && ! grep -q 'short1' $W/c3s.log"
newsrv; run c3d 1 same
check "C3 password 2 identical to password 1 refused; nothing written" "grep -q 'same as password 1' $W/c3d.log && grep -q 'must differ from password 1' $W/c3d.log && [ ! -e $W/srv/sadms-backup/etc/rclone.conf ] && ! grep -qF \"\$OPW1\" $W/c3d.log"

# C4 deletion unexpectedly enabled -> stop
newsrv; touch "$W/srv/sadms-backup/etc/PRUNE_ENABLED"; run c4 1 good
check "C4 stops if deletion is enabled on the server" "grep -q 'Deletion is unexpectedly enabled' $W/c4.log && [ ! -e $W/srv/sadms-backup/etc/rclone.conf ]"

# C5 real Google Drive section (content only; the connection test cannot reach Google here)
newsrv; run c5 0 good
g="$W/srv/sadms-backup/etc/rclone.conf"
check "C5 Drive section: type drive, scope drive.file, own client id + secret, full token" "grep -qx 'type = drive' $g && grep -qx 'scope = drive.file' $g && grep -qx 'client_id = $CID' $g && grep -qx 'client_secret = $CSEC' $g && grep -q '^token = {\"access_token\":\"ya29.TESTACCESS\".*\"refresh_token\":\"1//TESTREFRESH\"' $g && grep -qx 'remote = gdrive:SADMS-backups' $g"
check "C5 without Google the test reports a problem instead of claiming success" "grep -q 'test did not pass' $W/c5.log && ! grep -q 'RESULT: CONNECTED' $W/c5.log"

# C6 Google refuses the code exchange (REAL rclone v1.75.1 output captured with a fake client): the error is shown,
#    redacted, with the exit status; nothing is written; no secret, code, token or full URL reaches the screen
newsrv; AUTH_OUT=/dev/null AUTH_RC=2 AUTH_ERR="$PKG/tests/fixtures/authorize_invalid_client_stderr.txt" run c6 1 good
check "C6 stops with rclone's exit status and its (redacted) error line" "grep -q 'rclone authorize exit status: 2' $W/c6.log && grep -q 'invalid_client' $W/c6.log && grep -q 'Google rejected the Client ID / Client secret pair' $W/c6.log"
check "C6 nothing written on the server" "[ ! -e $W/srv/sadms-backup/etc/rclone.conf ]"
check "C6 no client id/secret, code, token or URL query on screen" "! grep -qE 'GOCSPX|abcdefghijklmnopqrstuvwxyz012345|FAKEAUTHCODE|ya29\\.|1//0g|state=[A-Za-z0-9]' $W/c6.log && grep -q '\\[client secret\\]' $W/c6.log && grep -q 'auth?\\[redacted\\]' $W/c6.log"

# C7 values pasted with a leading tab / trailing spaces are trimmed (they would make Google reject the client)
newsrv; PASTE_CID=$'\t'"$CID  " PASTE_CSEC="$CSEC "$'\r' run c7 0 good
g="$W/srv/sadms-backup/etc/rclone.conf"
check "C7 surrounding whitespace removed and reported; saved values exact" "grep -q 'around the Client ID were removed' $W/c7.log && grep -q 'around the Client secret were removed' $W/c7.log && grep -qx 'client_id = $CID' $g && grep -qx 'client_secret = $CSEC' $g"

# C8 rclone exits 0 but prints nothing usable -> clear stop, nothing written
newsrv; printf 'unexpected\n' > "$W/empty_auth.txt"; AUTH_OUT="$W/empty_auth.txt" AUTH_RC=0 run c8 1 good
check "C8 unreadable approval output stops safely; nothing written" "grep -q 'approval output could not be read' $W/c8.log && [ ! -e $W/srv/sadms-backup/etc/rclone.conf ]"

echo; echo "$pass passed, $fail failed"; [ "$fail" -eq 0 ]
