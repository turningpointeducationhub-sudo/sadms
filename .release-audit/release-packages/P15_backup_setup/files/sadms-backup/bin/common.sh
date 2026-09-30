#!/usr/bin/env bash
# SADMS backup — shared helpers. Sourced by the job scripts; never run directly.
#
# Layout on the server (outside every website folder):
#   ~/sadms-backup/bin/    these scripts + the checksum-verified rclone binary
#   ~/sadms-backup/etc/    backup.conf and rclone.conf (both chmod 600; secrets live ONLY here)
#   ~/sadms-backup/state/  heartbeats, last-run logs, the off-site verification ledger
#
# The only locations any script here ever deletes from are POD_ROOT (verified daily sets) and the remote's own
# daily/ and uploads/versions/ folders — and only via prune_backups.sh, which is disabled until PRUNE_ENABLED exists.

set -euo pipefail

SB_HOME="${SB_HOME:-$HOME/sadms-backup}"
SB_CONF="${SB_CONF:-$SB_HOME/etc/backup.conf}"
if [ ! -f "$SB_CONF" ]; then
  echo "sadms-backup: missing config $SB_CONF" >&2
  exit 2
fi
# shellcheck source=/dev/null
. "$SB_CONF"

export RCLONE_CONFIG="${RCLONE_CONFIG:-$SB_HOME/etc/rclone.conf}"
RCLONE_BIN="${RCLONE_BIN:-$SB_HOME/bin/rclone}"
STATE="$SB_HOME/state"
LEDGER="$STATE/offsite_ledger.tsv"
mkdir -p "$STATE"
chmod 700 "$STATE"

# Test hook only: lets the test suite simulate other dates. Never set in production.
TODAY="${SB_TODAY:-$(date -u +%F)}"

read -r -a RFLAGS <<< "${RCLONE_EXTRA_FLAGS:---transfers 2 --checkers 4 --buffer-size 8M --retries 3 --low-level-retries 10}"

log() { printf '[%s] %s\n' "$(date -u '+%Y-%m-%d %H:%M:%SZ')" "$*"; }
die() { log "ERROR: $*"; exit 1; }

rc() { "$RCLONE_BIN" "${RFLAGS[@]}" "$@"; }

# Days between a YYYY-MM-DD name and TODAY (GNU date).
age_days() { echo $(( ( $(date -u -d "$TODAY" +%s) - $(date -u -d "$1" +%s) ) / 86400 )); }

is_date_name() { [[ "$1" =~ ^20[0-9]{2}-[0-9]{2}-[0-9]{2}$ ]] && date -u -d "$1" +%F >/dev/null 2>&1; }

# Stable fingerprint of a set directory's file list (names + sizes), so a set that changes after upload is re-sent.
listing_sha() { (cd "$1" && find . -maxdepth 1 -type f ! -name '.*' -printf '%f %s\n' | LC_ALL=C sort | sha256sum | cut -c1-16); }

# Verify every manifest in a daily set: status=SUCCESS and both artefacts match their recorded SHA-256 + gzip -t.
verify_local_set() {
  local d="$1" m n=0 f h
  for m in "$d"/manifest_*.txt; do
    [ -f "$m" ] || continue
    n=$((n + 1))
    grep -qx 'status=SUCCESS' "$m" || { log "set $d: $(basename "$m") is not status=SUCCESS"; return 1; }
    for key in db_backup evidence_archive; do
      f=$(grep "^${key}_filename=" "$m" | head -1 | cut -d= -f2-)
      h=$(grep "^${key}_sha256=" "$m" | head -1 | cut -d= -f2-)
      [ -n "$f" ] && [ -n "$h" ] || { log "set $d: $(basename "$m") lacks $key entries"; return 1; }
      [ -f "$d/$f" ] || { log "set $d: missing $f"; return 1; }
      [ "$(sha256sum "$d/$f" | cut -d' ' -f1)" = "$h" ] || { log "set $d: checksum mismatch for $f"; return 1; }
      gzip -t "$d/$f" 2>/dev/null || { log "set $d: $f fails gzip -t"; return 1; }
    done
  done
  [ "$n" -gt 0 ] || { log "set $d: no manifest"; return 1; }
}

ledger_has() { # kind name listing_sha
  [ -f "$LEDGER" ] && awk -F'\t' -v k="$1" -v n="$2" -v s="$3" '$2==k && $3==n && $6==s && $7=="VERIFIED" {f=1} END {exit !f}' "$LEDGER"
}

ledger_add() { # kind name files bytes listing_sha result
  printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$(date -u +%FT%TZ)" "$1" "$2" "$3" "$4" "$5" "$6" >> "$LEDGER"
}

# E-mail through the hosting account's PHP mail() (Hostinger hsendmail). Returns non-zero if not handed over.
send_alert() {
  local subject="$1" body="$2"
  if [ -z "${ALERT_TO:-}" ] || [ -z "${ALERT_FROM:-}" ]; then
    log "ALERT NOT SENT (ALERT_TO/ALERT_FROM not configured): $subject"
    return 1
  fi
  SB_SUBJ="[SADMS backup] $subject" SB_BODY="$body" SB_TO="$ALERT_TO" SB_FROM="$ALERT_FROM" php -r '
    $h = "From: " . getenv("SB_FROM") . "\r\nContent-Type: text/plain; charset=UTF-8";
    exit(mail(getenv("SB_TO"), getenv("SB_SUBJ"), getenv("SB_BODY"), $h) ? 0 : 1);'
}

# Independent monitor (e.g. Healthchecks.io). suffix: "" = success, "/start", "/fail". Never fails the job.
# Callers send no log text: Google Drive figures (free space) must not reach a third party (Google Limited Use).
hc_ping() {
  local url="$1" suffix="$2" body="${3:-}"
  [ -n "$url" ] || return 0
  curl -fsS -m 10 --retry 3 -o /dev/null --data-raw "${body:0:200}" "$url$suffix" 2>/dev/null \
    || log "WARNING: monitor ping failed ($suffix)"
}

remote_free_mb() { # prints free MB of the remote, or nothing if the backend does not report it
  rc about "$REMOTE" --json 2>/dev/null | php -r '$j = json_decode(stream_get_contents(STDIN), true); if (isset($j["free"])) { echo intdiv((int) $j["free"], 1048576); }'
}
