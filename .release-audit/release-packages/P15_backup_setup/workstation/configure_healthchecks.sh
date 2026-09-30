#!/bin/bash
# SADMS backup — guided Healthchecks.io setup. Run it yourself in an ordinary Mac Terminal window:
#
#     bash ~/sadms-tools/configure_healthchecks.sh
#
# You paste the two ping URLs from your Healthchecks.io account (hidden). The script writes them into the server's
# ~/sadms-backup/etc/backup.conf (a backup of the previous file is kept next to it) and shows only non-secret results.
# A ping URL lets anyone report "all is well" for that check, so it is treated as a secret: it never appears on the
# screen, in shell history, in command arguments on the server, or in any file on this Mac.
# Nothing is pinged, scheduled or deleted by this script; the alert tests are run separately.
set -uo pipefail
umask 077

TEST="${SADMS_HC_TEST:-0}"            # test-suite hook only: "server" commands run locally
if [ "$TEST" = 1 ]; then
  SRV() { HOME="$SADMS_TEST_SERVER_HOME" bash -c "$1"; }
else
  SRV() { ssh -o BatchMode=yes -o ConnectTimeout=20 sadms-hostinger "$1"; }
fi

b() { printf '\n\033[1m%s\033[0m\n' "$*"; }
line() { printf '%s\n' "------------------------------------------------------------------------"; }
pause() { stty -echo < /dev/tty; printf '\n%s ' "$1"; read -r _ < /dev/tty; stty echo < /dev/tty; echo; }
hidden() { local __v; stty -echo < /dev/tty; printf '%s' "$1"; IFS= read -r __v < /dev/tty; stty echo < /dev/tty; echo; printf -v "$2" '%s' "$__v"; }
stop() { printf '\n\033[1mSTOPPED:\033[0m %s\n' "$1"; printf 'Tell Claude what you saw (never the ping URLs).\n'; exit 1; }
trim() { local v="$1"; v="${v#"${v%%[![:space:]]*}"}"; v="${v%"${v##*[![:space:]]}"}"; printf '%s' "$v"; }
cleanup() { stty echo < /dev/tty 2>/dev/null; unset U_OFF U_HEALTH; }
trap cleanup EXIT
# hc-ping.com/<uuid>  or  hc-ping.com/<ping key>/<slug>
valid() { [[ "$1" =~ ^https://hc-ping\.com/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$ ]] \
       || [[ "$1" =~ ^https://hc-ping\.com/[A-Za-z0-9_-]{22}/[a-z0-9_-]+$ ]]; }

clear
b "SADMS backup — connect the Healthchecks.io monitor"
line
echo "You will paste two ping URLs (hidden). Nothing is pinged, scheduled or deleted."
line

b "Checking the server..."
st=$(SRV 'f=~/sadms-backup/etc/backup.conf; [ -f "$f" ] || { echo NOCONF; exit 0; }
  o=$(grep -c "^HC_OFFSITE_URL=\"\"" "$f"); h=$(grep -c "^HC_HEALTH_URL=\"\"" "$f")
  oa=$(grep -c "^HC_OFFSITE_URL=" "$f"); ha=$(grep -c "^HC_HEALTH_URL=" "$f")
  echo "$o $h $oa $ha"' 2>/dev/null)
case "$st" in
  "1 1 1 1") echo "  server settings found; both monitor URLs are empty — OK";;
  NOCONF) stop "The server's backup settings file was not found.";;
  "") stop "Cannot reach the server.";;
  *) stop "The monitor URLs are already set on the server (or the settings file is unusual). Nothing was changed.";;
esac

b "Paste the two ping URLs"
echo "In Healthchecks.io open each check and copy its ping URL (it starts with https://hc-ping.com/)."
echo "Typing is hidden: nothing appears while you paste. Press Enter after each."
for i in 1 2 3; do
  echo; hidden '  Ping URL of the check "sadms-offsite": ' U_OFF; U_OFF=$(trim "$U_OFF")
  valid "$U_OFF" && break
  echo "  Not accepted: that is not a Healthchecks.io ping URL (https://hc-ping.com/...). Try again."
  [ "$i" = 3 ] && stop "No valid ping URL for sadms-offsite."
done
echo "  sadms-offsite: received (not shown)"
for i in 1 2 3; do
  hidden '  Ping URL of the check "sadms-health": ' U_HEALTH; U_HEALTH=$(trim "$U_HEALTH")
  if ! valid "$U_HEALTH"; then echo "  Not accepted: that is not a Healthchecks.io ping URL (https://hc-ping.com/...). Try again."
  elif [ "$U_HEALTH" = "$U_OFF" ]; then echo "  Not accepted: this is the SAME URL as sadms-offsite. Each check needs its own URL."
  else break; fi
  [ "$i" = 3 ] && stop "No valid, separate ping URL for sadms-health."
done
echo "  sadms-health: received (not shown)"

b "Saving on the server..."
# Values travel only in this SSH connection's input; the server builds the new file with shell built-ins.
res=$(printf '%s\n%s\n' "$U_OFF" "$U_HEALTH" | SRV 'set -e; umask 077; f=~/sadms-backup/etc/backup.conf
  IFS= read -r OFF; IFS= read -r HEALTH
  [ "$(grep -c "^HC_OFFSITE_URL=\"\"" "$f")" = 1 ] && [ "$(grep -c "^HC_HEALTH_URL=\"\"" "$f")" = 1 ] || { echo CHANGED; exit 0; }
  bak="$f.bak_$(date -u +%Y%m%dT%H%M%SZ)"; cp -p "$f" "$bak"
  while IFS= read -r l || [ -n "$l" ]; do
    case "$l" in
      HC_OFFSITE_URL=*) printf "HC_OFFSITE_URL=\"%s\"\n" "$OFF";;
      HC_HEALTH_URL=*)  printf "HC_HEALTH_URL=\"%s\"\n" "$HEALTH";;
      *) printf "%s\n" "$l";;
    esac
  done < "$f" > "$f.new"
  chmod 600 "$f.new"
  bash -n "$f.new" || { rm -f "$f.new"; echo SYNTAX; exit 0; }
  ok=$( (. "$f.new"; [ "$HC_OFFSITE_URL" = "$OFF" ] && [ "$HC_HEALTH_URL" = "$HEALTH" ] && [ "$HC_OFFSITE_URL" != "$HC_HEALTH_URL" ] && echo yes) )
  [ "$ok" = yes ] || { rm -f "$f.new"; echo VERIFY; exit 0; }
  [ "$(grep -vE "^HC_(OFFSITE|HEALTH)_URL=" "$f.new" | sha256sum)" = "$(grep -vE "^HC_(OFFSITE|HEALTH)_URL=" "$f" | sha256sum)" ] || { rm -f "$f.new"; echo OTHERLINES; exit 0; }
  mv "$f.new" "$f"; echo "WRITTEN ${bak##*/}"')
unset U_OFF U_HEALTH
case "$res" in
  WRITTEN*) echo "  saved (readable only by the hosting account); all other settings unchanged"
            echo "  previous settings kept as ~/sadms-backup/etc/${res#WRITTEN }";;
  CHANGED) stop "The server settings changed while this was running. Nothing was changed.";;
  *) stop "The settings were not saved ($res). Nothing was changed.";;
esac

b "Checking the saved settings (no URLs shown)..."
SRV '. ~/sadms-backup/etc/backup.conf
  for v in HC_OFFSITE_URL HC_HEALTH_URL; do eval "x=\${$v}"; case "$x" in https://hc-ping.com/*) echo "  $v: set (hc-ping.com)";; *) echo "  $v: NOT SET";; esac; done
  [ "$HC_OFFSITE_URL" != "$HC_HEALTH_URL" ] && echo "  the two checks use different URLs: OK"
  [ -z "${HC_PRUNE_URL:-}" ] && echo "  HC_PRUNE_URL: empty (cleanup stays disabled)"
  echo "  file permissions: $(stat -c %a ~/sadms-backup/etc/backup.conf)"'
line
b "Done. Tell Claude: \"Healthchecks configured\" (never the URLs). Claude then runs the alert tests."
