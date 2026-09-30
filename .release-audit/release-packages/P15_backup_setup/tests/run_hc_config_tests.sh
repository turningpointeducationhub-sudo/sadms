#!/bin/bash
# Tests for workstation/configure_healthchecks.sh through a real pseudo-terminal (expect). The "server" is a local
# folder holding a copy of the real backup.conf layout; no SSH, nothing pinged.
set -uo pipefail
PKG="$(cd -- "$(dirname -- "$0")/.." && pwd)"; CS="$PKG/workstation/configure_healthchecks.sh"
W="${KEEP_DIR:-$(mktemp -d)}"; [ -n "${KEEP_DIR:-}" ] || trap 'rm -rf "$W"' EXIT
pass=0; fail=0
check() { if eval "$2"; then echo "PASS: $1"; pass=$((pass + 1)); else echo "FAIL: $1"; fail=$((fail + 1)); fi; }
mkdir -p "$W/shim"; printf '#!/bin/bash\n[ "$1" = -c ] && [ "$2" = %%a ] && exec /usr/bin/stat -f %%Lp "$3"\nexec /usr/bin/stat "$@"\n' > "$W/shim/stat"; chmod +x "$W/shim/stat"

U1='https://hc-ping.com/1b4e28ba-2fa1-11d2-883f-0016d3cca427'
U2='https://hc-ping.com/AbCdEfGhIjKlMnOpQrStUv/sadms-health'
newsrv() { rm -rf "$W/srv"; mkdir -p "$W/srv/sadms-backup/etc"; sed -e 's/^ALERT_TO=.*/ALERT_TO="owner@example.com"/' \
  -e 's/^ALERT_FROM=.*/ALERT_FROM="SADMS Backup <alerts@sadms.shop>"   # best-effort/' "$PKG/files/sadms-backup/etc/backup.conf.example" > "$W/srv/sadms-backup/etc/backup.conf"; chmod 600 "$W/srv/sadms-backup/etc/backup.conf"; }
run() { # label url1 url2 [url2-retry]
  PATH="$W/shim:$PATH" SADMS_HC_TEST=1 SADMS_TEST_SERVER_HOME="$W/srv" CS="$CS" A="$2" B="$3" C="${4:-}" expect -c '
    set timeout 30
    log_file -noappend '"$W/$1.log"'
    spawn bash $env(CS)
    expect {
      "sadms-offsite\": " { send -- "$env(A)\r" }
      "STOPPED" { expect eof; exit 3 }
    }
    expect {
      "sadms-health\": " { send -- "$env(B)\r" }
      "Try again" { expect "sadms-offsite\": "; send -- "$env(A)\r"; expect "sadms-offsite\": "; send -- "$env(A)\r"; expect eof; exit 0 }
    }
    if {$env(C) ne ""} { expect "sadms-health\": "; send -- "$env(C)\r" }
    expect eof' > /dev/null 2>&1
}
conf="$W/srv/sadms-backup/etc/backup.conf"

newsrv; before=$(grep -vE '^HC_(OFFSITE|HEALTH)_URL=' "$conf" | shasum -a 256)
run h1 "$U1" "$U2"
check "H1 both URLs saved exactly; loads as shell settings" "(. $conf; [ \"\$HC_OFFSITE_URL\" = '$U1' ] && [ \"\$HC_HEALTH_URL\" = '$U2' ])"
check "H1 every other setting unchanged; HC_PRUNE_URL stays empty" "[ \"\$(grep -vE '^HC_(OFFSITE|HEALTH)_URL=' $conf | shasum -a 256)\" = \"$before\" ] && grep -q '^HC_PRUNE_URL=\"\"' $conf"
check "H1 permissions 600; previous file kept as .bak_*" "[ \"\$(/usr/bin/stat -f %Lp $conf)\" = 600 ] && ls $W/srv/sadms-backup/etc/backup.conf.bak_* >/dev/null 2>&1 && grep -q '^HC_OFFSITE_URL=\"\"' $W/srv/sadms-backup/etc/backup.conf.bak_*"
check "H1 URLs never on screen; only non-secret results" "! grep -q '1b4e28ba' $W/h1.log && ! grep -q 'AbCdEfGhIj' $W/h1.log && grep -q 'HC_OFFSITE_URL: set (hc-ping.com)' $W/h1.log && grep -q 'different URLs: OK' $W/h1.log"

h0=$(shasum -a 256 < "$conf"); run h2 "$U1" "$U2"
check "H2 re-run stops when URLs are already set; file unchanged" "grep -q 'already set on the server' $W/h2.log && [ \"\$(shasum -a 256 < $conf)\" = \"$h0\" ]"

newsrv; run h3 "https://example.com/ping/abc" "$U2"
check "H3 non-Healthchecks URL refused 3 times -> stop; nothing written; not echoed" "grep -q 'No valid ping URL for sadms-offsite' $W/h3.log && grep -q '^HC_OFFSITE_URL=\"\"' $conf && ! grep -q 'example.com/ping' $W/h3.log"

newsrv; run h4 "$U1" "$U1" "$U2"
check "H4 same URL for both checks refused, then a separate one accepted" "grep -q 'SAME URL as sadms-offsite' $W/h4.log && (. $conf; [ \"\$HC_HEALTH_URL\" = '$U2' ])"

newsrv; run h5 "  $U1 " "$U2"
check "H5 spaces around a pasted URL are trimmed" "(. $conf; [ \"\$HC_OFFSITE_URL\" = '$U1' ])"

echo; echo "$pass passed, $fail failed"; [ "$fail" -eq 0 ]
