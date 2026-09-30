#!/bin/bash
# SADMS backup — guided Google Drive connection. Run it yourself in an ordinary Mac Terminal window:
#
#     bash ~/sadms-tools/connect_backup_drive.sh
#
# It asks you for three things only:
#   1. your Google sign-in client (Client ID + Client secret, pasted — input hidden),
#   2. two encryption passwords that YOU create and save in your password manager first; you paste each twice into
#      hidden prompts. This script never generates, displays or echoes them;
#   3. approval in your browser (you sign in to the BUSINESS backup account and click Allow).
# Then it writes the server's ~/sadms-backup/etc/rclone.conf and tests the connection.
#
# Secrets (client secret, Google token, passwords) exist only in this script's memory and travel to the server inside
# the encrypted SSH connection's input — never as command arguments on the server, never written on this Mac, never
# printed, never in shell history (nothing secret is typed on a command line). Only non-secret progress is shown.
# Nothing is uploaded except a tiny connection-test file; nothing is scheduled; nothing is deleted. If a Drive
# connection already exists on the server it stops unchanged.
set -uo pipefail
umask 077

R="${SADMS_RCLONE:-$HOME/sadms-tools/bin/rclone}"
PY=/usr/bin/python3
TEST="${SADMS_CONNECT_TEST:-0}"      # test-suite hook only: runs "server" commands locally, no browser, no Google
if [ "$TEST" = 1 ]; then
  SRV() { HOME="$SADMS_TEST_SERVER_HOME" bash -c "$1"; }
else
  SRV() { ssh -o BatchMode=yes -o ConnectTimeout=20 sadms-hostinger "$1"; }
fi

b() { printf '\n\033[1m%s\033[0m\n' "$*"; }
line() { printf '%s\n' "------------------------------------------------------------------------"; }
# Pauses are hidden too, and whatever is typed is discarded, so an accidental paste of a password never appears.
pause() { stty -echo < /dev/tty; printf '\n%s ' "$1"; read -r _ < /dev/tty; stty echo < /dev/tty; echo; }
stop() { printf '\n\033[1mSTOPPED:\033[0m %s\n' "$1"; printf 'Nothing secret was saved on the server. Tell Claude what you saw (no passwords or codes).\n'; exit 1; }
# Hidden input: echo is switched off BEFORE the prompt is shown (read -s alone leaves a tiny window in which pasted
# text can still be echoed) and always switched back on, whatever happens.
hidden() { local __v; stty -echo < /dev/tty; printf '%s' "$1"; IFS= read -r __v < /dev/tty; stty echo < /dev/tty; echo; printf -v "$2" '%s' "$__v"; }
WORK=$(mktemp -d "${TMPDIR:-/tmp}/sadms-connect.XXXXXX"); chmod 700 "$WORK"   # sanitized messages only; deleted on exit
cleanup() { stty echo < /dev/tty 2>/dev/null; rm -rf "$WORK"; unset CID CSEC BLOB OUT PAY TOKEN PW1 PW2 C O1 O2 CONF; }
trim() { local v="$1"; v="${v#"${v%%[![:space:]]*}"}"; v="${v%"${v##*[![:space:]]}"}"; printf '%s' "$v"; }
# Redact anything secret before it reaches the screen: the pasted client values, query strings of URLs (state, code,
# client ids), OAuth tokens and long encoded strings. Lines are redacted, never hidden, so real errors stay visible.
sanitize() {
  SC_ID="${CID:-}" SC_SEC="${CSEC:-}" "$PY" -u -c '
import os, re, sys
cid, sec = os.environ.get("SC_ID", ""), os.environ.get("SC_SEC", "")
for line in sys.stdin:
    line = re.sub(r"(https?://[^\s\"?]+)\?[^\s\"]*", r"\1?[redacted]", line)
    for v, lab in ((sec, "[client secret]"), (cid, "[client id]")):
        if v:
            line = line.replace(v, lab)
    line = re.sub(r"\b(state|code|client_id|client_secret|access_token|refresh_token|id_token)=[^&\s\"]*", r"\1=[redacted]", line)
    line = re.sub(r"ya29\.[\w.-]+|1//[\w.-]+", "[redacted token]", line)
    line = re.sub(r"[A-Za-z0-9+/_=-]{40,}", "[redacted]", line)
    sys.stdout.write(line)
    sys.stdout.flush()
'
}
trap cleanup EXIT

clear
b "SADMS backup — connect Google Drive (about 5 minutes)"
line
echo "You will: paste your Google sign-in client, paste two encryption passwords you create"
echo "in your password manager, and approve access in the browser. Every paste is hidden and"
echo "nothing secret is ever shown. Nothing is scheduled or deleted."
line

# --- checks (no changes) -----------------------------------------------------------------------------------------------
b "Checking..."
[ -x "$R" ] && "$R" version 2>/dev/null | sed -n 1p | grep -q 'v1.75.1' || stop "rclone v1.75.1 not found at $R."
[ -x "$PY" ] || stop "python3 is not available on this Mac."
[ "$(SRV 'test -x ~/sadms-backup/bin/rclone && echo ok' 2>/dev/null)" = ok ] || stop "Cannot reach the server or the backup tools are missing."
case "$(SRV 'if [ -e ~/sadms-backup/etc/rclone.conf ]; then echo EXISTS; else echo NONE; fi')" in
  NONE) echo "  server: no Drive connection yet — OK";;
  EXISTS) stop "A Drive connection already exists on the server. Nothing was changed.";;
  *) stop "Could not check the server's existing configuration.";;
esac
[ "$(SRV 'test -e ~/sadms-backup/etc/PRUNE_ENABLED && echo ENABLED || echo disabled')" = disabled ] || stop "Deletion is unexpectedly enabled on the server."
echo "  deletion: disabled — OK"

# --- 1. sign-in client --------------------------------------------------------------------------------------------------
b "Action 1 of 3 — your Google sign-in client"
echo "Open the password-manager entry \"SADMS backup — Google sign-in client\" (created in Google Cloud)."
echo "Typing is hidden: nothing appears while you paste. Press Enter after each."
for i in 1 2 3; do
  echo; hidden '  Paste the Client ID: ' CID
  t=$(trim "$CID"); [ "$t" != "$CID" ] && echo "  (extra spaces/line breaks around the Client ID were removed)"; CID=$t
  [[ "$CID" =~ ^[0-9]+-[A-Za-z0-9_]+\.apps\.googleusercontent\.com$ ]] && break
  echo "  That does not look like a Client ID (it ends with .apps.googleusercontent.com). Try again."
  [ "$i" = 3 ] && stop "No valid Client ID."
done
for i in 1 2 3; do
  hidden '  Paste the Client secret: ' CSEC
  t=$(trim "$CSEC"); [ "$t" != "$CSEC" ] && echo "  (extra spaces/line breaks around the Client secret were removed)"; CSEC=$t; unset t
  [ "${#CSEC}" -ge 20 ] && break
  echo "  That looks too short for a Client secret. Try again."
  [ "$i" = 3 ] && stop "No valid Client secret."
done
echo "  received (not shown)"

# --- 2. encryption passwords (created in YOUR password manager; never generated, shown or echoed here) -------------
b "Action 2 of 3 — your two encryption passwords"
echo "In your password manager, create two NEW entries using its password generator:"
echo "  \"SADMS backup — encryption password 1\"  and  \"SADMS backup — encryption password 2\""
echo "  - at least 20 characters each, two different passwords, never used before (not an earlier pair);"
echo "  - keep a sealed paper copy, printed from the password manager, somewhere separate from this Mac."
echo "Without BOTH, nobody (not you, not your developer, not Claude) can ever read the backups."
echo "Copy each password from the password manager and paste it here. Nothing appears while you paste,"
echo "and this script never shows it. Never paste these passwords anywhere else."
pause "When both entries are saved, press Enter..."
askpw() { # $1 = 1|2 -> sets PW1 / PW2 after a confirmed, valid entry
  local n="$1" a c i
  for i in 1 2 3; do
    hidden "  Paste encryption password $n: " a
    if [ "${#a}" -lt 20 ]; then echo "  Not accepted: shorter than 20 characters. Use the password manager's generator."; continue; fi
    if [ "$a" != "$(trim "$a")" ]; then echo "  Not accepted: it starts or ends with a space or line break. Copy the password only."; continue; fi
    hidden "  Paste encryption password $n again to confirm: " c
    if [ "$a" != "$c" ]; then echo "  Not accepted: the two pastes differ. Try again."; continue; fi
    printf -v "PW$n" '%s' "$a"
    echo "  password $n: accepted"
    return 0
  done
  return 1
}
askpw 1 || stop "Encryption password 1 was not accepted after 3 tries."
for j in 1 2 3; do
  askpw 2 || stop "Encryption password 2 was not accepted after 3 tries."
  [ "$PW2" != "$PW1" ] && break
  unset PW2
  echo "  Not accepted: password 2 is the same as password 1. Use a different password."
  [ "$j" = 3 ] && stop "Password 2 must differ from password 1."
done

# --- 3. browser approval -----------------------------------------------------------------------------------------------
b "Action 3 of 3 — approve in your browser"
echo "A browser window opens. Sign in with the BUSINESS backup account (check the account"
echo "if you are signed in to several), then click Continue / Allow."
echo "If Google says the app is unverified, continue ONLY if the app name shown is exactly"
echo "\"SADMS Backup\" (your own app): Advanced -> Go to SADMS Backup."
pause "Press Enter to open the browser..."
BLOB=$(printf '{"client_id":"%s","client_secret":"%s","scope":"drive.file"}' "$CID" "$CSEC" | base64 | tr -d '=\n')
if [ "$TEST" != 1 ] && lsof -nP -iTCP:53682 -sTCP:LISTEN >/dev/null 2>&1; then
  stop "Another sign-in helper is still running (port 53682). Close other Terminal windows running this setup, then run it again."
fi
ERRF="$WORK/authorize_messages.txt"
if [ "$TEST" = 1 ]; then      # test hooks: canned rclone output, stderr and exit status
  OUT=$(cat "${SADMS_TEST_AUTH_OUTPUT:-/dev/null}"); ARC=${SADMS_TEST_AUTH_RC:-0}
  if [ -n "${SADMS_TEST_AUTH_STDERR:-}" ]; then sanitize < "$SADMS_TEST_AUTH_STDERR" | tee "$ERRF" >&2; else : > "$ERRF"; fi
else
  OUT=$("$R" authorize drive "$BLOB" 2> >(sanitize | tee "$ERRF" >&2)); ARC=$?
  sleep 1   # let the message filter finish writing
fi
unset BLOB
if [ "$ARC" -ne 0 ]; then
  unset OUT
  err=$(grep -E '^Error:|Fatal error:' "$ERRF" | head -1 | sed -E 's/^.*(Error:|Fatal error:) *//')
  printf '\n  rclone authorize exit status: %s\n  rclone reported: %s\n' "$ARC" "${err:-(no error line was printed)}"
  case "$err" in
    *invalid_client*) hint="Google rejected the Client ID / Client secret pair. Re-copy both from your password manager (whole values, nothing else) and run again. If the saved secret is uncertain, open the SAME client in Google Cloud -> Clients -> add a new client secret there (this does not recreate the client), save it, and run again.";;
    *invalid_grant*) hint="The one-time sign-in code was expired or already used. Run again and approve promptly.";;
    *access_denied*|*denied*) hint="Access was not approved in the browser.";;
    *redirect*) hint="The sign-in redirect was refused; tell Claude the line above.";;
    *) hint="Tell Claude the two lines above (they contain no secrets).";;
  esac
  stop "Google access was not completed. $hint"
fi
PAY=$(printf '%s\n' "$OUT" | awk '/--->/ {f=1; next} /<---/ {f=0} f' | tr -d '\r\n ')
unset OUT
TOKEN=$(printf '%s' "$PAY" | "$PY" -c '
import sys, json, base64
s = sys.stdin.read().strip()
try:
    if s.startswith("{"):
        tok = s
    else:
        m = json.loads(base64.b64decode(s + "=" * (-len(s) % 4)))
        tok = m["token"]
    t = json.loads(tok)
    assert t.get("refresh_token") and t.get("access_token")
    print(json.dumps(t, separators=(",", ":")))
except Exception:
    sys.exit(1)
') || stop "rclone finished (exit status 0) but its approval output could not be read ($(printf '%s\n' "$OUT" | wc -l | tr -d ' ') output lines, not shown). Nothing was saved. Tell Claude this line."
unset PAY
echo "  Google access approved (not shown)"

# --- write the server configuration -------------------------------------------------------------------------------------
b "Saving the connection on the server..."
O1=$(printf '%s\n' "$PW1" | "$R" obscure -); O2=$(printf '%s\n' "$PW2" | "$R" obscure -)
unset PW1 PW2
if [ "$TEST" = 1 ] && [ -n "${SADMS_TEST_DRIVE_LOCAL:-}" ]; then
  GD=$(printf '[gdrive]\ntype = local\n# test stand-in for: drive, scope drive.file, client %s\n' "${CID%%-*}")
else
  GD=$(printf '[gdrive]\ntype = drive\nclient_id = %s\nclient_secret = %s\nscope = drive.file\ntoken = %s\n' "$CID" "$CSEC" "$TOKEN")
fi
CONF=$(printf '%s\n\n[sadms-crypt]\ntype = crypt\nremote = gdrive:%sSADMS-backups\nfilename_encryption = standard\ndirectory_name_encryption = true\npassword = %s\npassword2 = %s\n' \
  "$GD" "${SADMS_TEST_DRIVE_LOCAL:+$SADMS_TEST_DRIVE_LOCAL/}" "$O1" "$O2")
unset CID CSEC TOKEN O1 O2 GD
res=$(printf '%s\n' "$CONF" | SRV 'set -e; umask 077; f=~/sadms-backup/etc/rclone.conf; if [ -e "$f" ]; then echo EXISTS; exit 0; fi; cat > "$f.new"; chmod 600 "$f.new"; mv "$f.new" "$f"; echo WRITTEN')
unset CONF
[ "$res" = WRITTEN ] || stop "The server configuration was not written ($res)."
echo "  saved (readable only by the hosting account)"

# --- verify ---------------------------------------------------------------------------------------------------------------
b "Testing the connection..."
vout=$(SRV 'export RCLONE_CONFIG=~/sadms-backup/etc/rclone.conf; R=~/sadms-backup/bin/rclone; ok=1
  echo "  connections: $($R listremotes | tr "\n" " ")"
  free=$($R about sadms-crypt: 2>/dev/null | awk -F": *" "/^Free:/ {print \$2}")
  echo "  free space in the Drive: ${free:-not reported}"
  n=$(head -c 12 /dev/urandom | od -An -tx1 | tr -d " \n")
  printf "SADMS backup connection test %s\n" "$n" | $R rcat sadms-crypt:control/connection_test.txt || ok=0
  [ "$($R cat sadms-crypt:control/connection_test.txt 2>/dev/null)" = "SADMS backup connection test $n" ] && echo "  encrypted write + read back: OK" || { echo "  encrypted write + read back: FAILED"; ok=0; }
  raw=$($R lsf gdrive:'"${SADMS_TEST_DRIVE_LOCAL:+$SADMS_TEST_DRIVE_LOCAL/}"'SADMS-backups 2>/dev/null)
  if [ -n "$raw" ] && ! printf "%s\n" "$raw" | grep -qx "control/"; then echo "  names stored at Google are encrypted: OK"; else echo "  names stored at Google are encrypted: FAILED"; ok=0; fi
  test -e ~/sadms-backup/etc/PRUNE_ENABLED && { echo "  deletion: ENABLED (unexpected)"; ok=0; } || echo "  deletion: disabled"
  [ $ok = 1 ] && echo "RESULT: CONNECTED" || echo "RESULT: PROBLEM"' 2>&1)
printf '%s\n' "$vout"
line
if printf '%s\n' "$vout" | grep -qx 'RESULT: CONNECTED'; then
  b "Done. Tell Claude: \"Drive connected\" (no passwords or codes). You can close this window."
else
  b "The connection was saved but the test did not pass. Tell Claude the lines above (they contain no secrets)."
fi
