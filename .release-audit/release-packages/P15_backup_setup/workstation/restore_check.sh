#!/bin/bash
# SADMS backup — guided recovery check on this Mac. Run it yourself in an ordinary Mac Terminal window:
#
#     bash ~/sadms-tools/restore_check.sh
#
# It proves the OFF-SERVER copy can be recovered WITHOUT the server, exactly as after losing it:
#   1. your Google sign-in client (Client ID + Client secret from your password manager — hidden paste),
#   2. your two encryption passwords from your password manager (hidden paste; checked against the backup),
#   3. approval in your browser (the BUSINESS backup account),
# then runs restore_test.sh: download -> decrypt -> checksums -> database restored into a throw-away container with
# no network -> every photo checked against the checksums recorded when it was backed up.
#
# Secrets exist only in this script's memory and in the environment of the rclone processes it starts: nothing is
# written to disk (the rclone config file used is empty and deleted at the end), nothing secret is printed or echoed.
# Nothing is deleted on Google Drive and nothing changes on the server. The only thing written to the Drive is the
# small control/restore_ok.txt marker (dates and counts only).
set -uo pipefail
umask 077

R="${SADMS_RCLONE:-$HOME/sadms-tools/bin/rclone}"
RT="${SADMS_RESTORE_TEST:-$HOME/sadms-tools/restore_test.sh}"
PY=/usr/bin/python3
TEST="${SADMS_RESTORECHECK_TEST:-0}"  # test-suite hook only: local stand-in Drive, canned approval, no browser

b() { printf '\n\033[1m%s\033[0m\n' "$*"; }
line() { printf '%s\n' "------------------------------------------------------------------------"; }
# Pauses and inputs are hidden; an accidental paste at a pause is discarded and never appears.
pause() { stty -echo < /dev/tty; printf '\n%s ' "$1"; read -r _ < /dev/tty; stty echo < /dev/tty; echo; }
hidden() { local __v; stty -echo < /dev/tty; printf '%s' "$1"; IFS= read -r __v < /dev/tty; stty echo < /dev/tty; echo; printf -v "$2" '%s' "$__v"; }
stop() { printf '\n\033[1mSTOPPED:\033[0m %s\n' "$1"; printf 'Nothing was changed. Tell Claude what you saw (no passwords or codes).\n'; exit 1; }
trim() { local v="$1"; v="${v#"${v%%[![:space:]]*}"}"; v="${v%"${v##*[![:space:]]}"}"; printf '%s' "$v"; }
WORK=$(mktemp -d "${TMPDIR:-/tmp}/sadms-restorecheck.XXXXXX"); chmod 700 "$WORK"
cleanup() {
  stty echo < /dev/tty 2>/dev/null; rm -rf "$WORK"
  unset CID CSEC BLOB OUT PAY TOKEN P1 P2 RCLONE_CONFIG_GDRIVE_CLIENT_ID RCLONE_CONFIG_GDRIVE_CLIENT_SECRET \
    RCLONE_CONFIG_GDRIVE_TOKEN RCLONE_CONFIG_SADMSCRYPT_PASSWORD RCLONE_CONFIG_SADMSCRYPT_PASSWORD2
}
trap cleanup EXIT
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

clear
b "SADMS backup — recovery check on this Mac (about 10 minutes)"
line
echo "You will paste your Google sign-in client and your two encryption passwords (all hidden),"
echo "then approve in the browser. Nothing is deleted and nothing on the server changes."
line

# --- checks (no changes) -------------------------------------------------------------------------------------------
b "Checking this Mac..."
[ -x "$R" ] && "$R" version 2>/dev/null | sed -n 1p | grep -q 'v1.75.1' || stop "rclone v1.75.1 not found at $R."
[ -f "$RT" ] || stop "restore_test.sh not found at $RT."
[ -x "$PY" ] || stop "python3 is not available on this Mac."
if [ "$TEST" != 1 ]; then
  docker info >/dev/null 2>&1 || stop "Docker is not running. Start Docker Desktop, wait until it says running, then run this again."
  fdesetup status 2>/dev/null | grep -q 'FileVault is On' || stop "FileVault (disk encryption) is off. The check downloads customer data; turn FileVault on first."
fi
echo "  rclone, Docker and disk encryption: OK"

# Isolated rclone configuration: an empty file in the private work folder; remotes come from the environment only.
export RCLONE_CONFIG="$WORK/empty.conf"; : > "$RCLONE_CONFIG"
export PATH="$(dirname "$R"):$PATH"

# --- 1. sign-in client ----------------------------------------------------------------------------------------------
b "Action 1 of 3 — your Google sign-in client"
echo "Open the password-manager entry \"SADMS backup — Google sign-in client\"."
echo "Typing is hidden: nothing appears while you paste. Press Enter after each."
for i in 1 2 3; do
  echo; hidden '  Paste the Client ID: ' CID; CID=$(trim "$CID")
  [[ "$CID" =~ ^[0-9]+-[A-Za-z0-9_]+\.apps\.googleusercontent\.com$ ]] && break
  echo "  That does not look like a Client ID (it ends with .apps.googleusercontent.com). Try again."
  [ "$i" = 3 ] && stop "No valid Client ID."
done
for i in 1 2 3; do
  hidden '  Paste the Client secret: ' CSEC; CSEC=$(trim "$CSEC")
  [ "${#CSEC}" -ge 20 ] && break
  echo "  That looks too short for a Client secret. Try again."
  [ "$i" = 3 ] && stop "No valid Client secret."
done
echo "  received (not shown)"

# --- 2. encryption passwords ------------------------------------------------------------------------------------------
b "Action 2 of 3 — your two encryption passwords"
echo "Open \"SADMS backup — encryption password 1\" and \"... password 2\" in your password manager."
echo "Paste each when asked. Nothing appears while you paste, and they are never shown."
for i in 1 2 3; do
  hidden '  Paste encryption password 1: ' P1; hidden '  Paste encryption password 2: ' P2
  if [ "$P1" != "$(trim "$P1")" ] || [ "$P2" != "$(trim "$P2")" ]; then echo "  Not accepted: a paste starts or ends with a space or line break. Copy the password only."
  elif [ "${#P1}" -lt 20 ] || [ "${#P2}" -lt 20 ]; then echo "  Not accepted: shorter than 20 characters — check you copied the right entries."
  elif [ "$P1" = "$P2" ]; then echo "  Not accepted: both pastes are the same password."
  else echo "  received (not shown) — they are checked against the backup after the browser step"; break; fi
  [ "$i" = 3 ] && stop "Passwords not accepted after 3 tries."
done
export RCLONE_CONFIG_SADMSCRYPT_PASSWORD RCLONE_CONFIG_SADMSCRYPT_PASSWORD2
RCLONE_CONFIG_SADMSCRYPT_PASSWORD=$(printf '%s\n' "$P1" | "$R" obscure -)
RCLONE_CONFIG_SADMSCRYPT_PASSWORD2=$(printf '%s\n' "$P2" | "$R" obscure -)
unset P1 P2

# --- 3. browser approval ----------------------------------------------------------------------------------------------
b "Action 3 of 3 — approve in your browser"
echo "A browser window opens. Sign in with the BUSINESS backup account, then click Continue / Allow."
echo "If Google says the app is unverified, continue ONLY if the app name is exactly \"SADMS Backup\"."
pause "Press Enter to open the browser..."
ERRF="$WORK/authorize_messages.txt"
if [ "$TEST" = 1 ]; then
  OUT=$(cat "${SADMS_TEST_AUTH_OUTPUT:-/dev/null}"); ARC=${SADMS_TEST_AUTH_RC:-0}; : > "$ERRF"
else
  lsof -nP -iTCP:53682 -sTCP:LISTEN >/dev/null 2>&1 && stop "Another sign-in helper is still running (port 53682). Close other Terminal windows running a SADMS setup, then run this again."
  BLOB=$(printf '{"client_id":"%s","client_secret":"%s","scope":"drive.file"}' "$CID" "$CSEC" | base64 | tr -d '=\n')
  OUT=$("$R" authorize drive "$BLOB" 2> >(sanitize | tee "$ERRF" >&2)); ARC=$?
  unset BLOB; sleep 1
fi
if [ "$ARC" -ne 0 ]; then
  unset OUT
  err=$(grep -E '^Error:|Fatal error:' "$ERRF" | head -1 | sed -E 's/^.*(Error:|Fatal error:) *//')
  printf '\n  rclone authorize exit status: %s\n  rclone reported: %s\n' "$ARC" "${err:-(no error line was printed)}"
  stop "Google access was not completed."
fi
PAY=$(printf '%s\n' "$OUT" | awk '/--->/ {f=1; next} /<---/ {f=0} f' | tr -d '\r\n '); unset OUT
TOKEN=$(printf '%s' "$PAY" | "$PY" -c '
import sys, json, base64
s = sys.stdin.read().strip()
try:
    tok = s if s.startswith("{") else json.loads(base64.b64decode(s + "=" * (-len(s) % 4)))["token"]
    t = json.loads(tok); assert t.get("access_token")
    print(json.dumps(t, separators=(",", ":")))
except Exception:
    sys.exit(1)
') || stop "The browser approval could not be read. Nothing was changed."
unset PAY
echo "  Google access approved (not shown)"

if [ "$TEST" = 1 ]; then
  export RCLONE_CONFIG_GDRIVE_TYPE=local
  export RCLONE_CONFIG_SADMSCRYPT_REMOTE="gdrive:$SADMS_TEST_DRIVE_LOCAL/SADMS-backups"
else
  export RCLONE_CONFIG_GDRIVE_TYPE=drive RCLONE_CONFIG_GDRIVE_SCOPE=drive.file
  export RCLONE_CONFIG_GDRIVE_CLIENT_ID="$CID" RCLONE_CONFIG_GDRIVE_CLIENT_SECRET="$CSEC" RCLONE_CONFIG_GDRIVE_TOKEN="$TOKEN"
  export RCLONE_CONFIG_SADMSCRYPT_REMOTE="gdrive:SADMS-backups"
fi
export RCLONE_CONFIG_SADMSCRYPT_TYPE=crypt RCLONE_CONFIG_SADMSCRYPT_FILENAME_ENCRYPTION=standard \
  RCLONE_CONFIG_SADMSCRYPT_DIRECTORY_NAME_ENCRYPTION=true
unset CID TOKEN

# --- key check: the passwords must open the backup ----------------------------------------------------------------
b "Checking your passwords against the backup..."
if "$R" cat sadmscrypt:control/connection_test.txt 2>/dev/null | grep -q '^SADMS backup connection test '; then
  echo "  your recorded passwords open the encrypted backup: OK"
else
  stop "Your passwords did not open the backup (or the Drive is not reachable). Check you used the entries \"SADMS backup — encryption password 1\" and \"2\" (not an older pair), then run again."
fi

# --- restore test ---------------------------------------------------------------------------------------------------
b "Downloading, decrypting and restoring (several minutes; progress below)..."
line
set +e
bash "$RT" --remote sadmscrypt: ${SADMS_RESTORE_ARGS:-} 2>&1 | sanitize
rrc=${PIPESTATUS[0]}
line
# Older-photo recovery: the server's synthetic self-test (selftest_versions.sh) left a replaced and a deleted photo;
# confirm independently, from this Mac, that both come back byte-for-byte from the older restore point.
VT="${SADMS_VERSION_TEST:-$(dirname "$RT")/version_recovery_test.sh}"
b "Checking older-photo recovery (synthetic test photos)..."
if [ -f "$VT" ]; then
  bash "$VT" --remote sadmscrypt: 2>&1 | sanitize
  vrc=${PIPESTATUS[0]}
else
  echo "  version_recovery_test.sh not found at $VT"; vrc=1
fi
line
[ "$rrc" -eq 0 ] && [ "$vrc" -ne 0 ] && rrc=$vrc
if [ "$rrc" -eq 0 ]; then
  b "Recovery check PASSED. Tell Claude: \"restore check passed\" (no passwords or codes)."
  echo "Do NOT create the PRUNE_ENABLED file mentioned above — cleanup stays off until you approve it separately."
else
  b "Recovery check did NOT pass. Tell Claude the RESULT line above (it contains no secrets)."
fi
exit "$rrc"
