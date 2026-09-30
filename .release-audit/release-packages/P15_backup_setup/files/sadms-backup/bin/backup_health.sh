#!/usr/bin/env bash
# SADMS backup — daily health check (run through run_job.sh so a problem e-mails + pings "fail").
#
# Independent of the jobs it checks: it looks at their RESULTS, so it also catches a job that never started.
#   - today's DB + delivery-proof set exists, status=SUCCESS, checksums valid   (the existing 21:30 job)
#   - today's off-site run left an "ok" heartbeat                                (offsite_sync.sh)
#   - today's set and today's uploads mirror are VERIFIED in the ledger
#   - the remote has enough free space
#   - the last workstation restore test is recent (once one has run)
# It cannot detect this hosting account being down — the external monitor (Healthchecks.io) does, because this
# check's success ping stops arriving.
#
# Usage: backup_health.sh            exit 1 and list problems if any (run_job.sh e-mails them)
#        backup_health.sh --digest   additionally e-mail a summary even when all is well (weekly)

SB_BIN="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=common.sh
. "$SB_BIN/common.sh"

problems=(); info=()

d="$POD_ROOT/$TODAY"
if [ ! -d "$d" ]; then
  problems+=("No database backup for $TODAY in $POD_ROOT — the 21:30 backup job did not run or failed before writing.")
elif ! verify_local_set "$d" > /dev/null; then
  problems+=("Today's database backup ($TODAY) is incomplete or fails its checksums.")
else
  info+=("Database + delivery-proof backup $TODAY: present, SUCCESS, checksums valid.")
fi

hb="$STATE/heartbeat_offsite"
if [ ! -f "$hb" ]; then
  problems+=("The off-site job has never completed.")
elif [ "$(cut -c1-10 "$hb")" != "$TODAY" ]; then
  problems+=("The off-site job did not run today (last: $(cat "$hb")).")
elif ! grep -q ' ok ' "$hb"; then
  problems+=("The off-site job failed today: $(cat "$hb").")
else
  info+=("Off-site job today: $(cat "$hb").")
fi

if [ -d "$d" ]; then
  if ledger_has daily "$TODAY" "$(listing_sha "$d")"; then
    info+=("Off-site copy of $TODAY: VERIFIED.")
  else
    problems+=("Today's database backup is NOT verified off-site.")
  fi
fi
if [ -f "$LEDGER" ] && awk -F'\t' -v t="$TODAY" '$2=="uploads" && $3==t && $7=="VERIFIED" {f=1} END {exit !f}' "$LEDGER"; then
  info+=("Uploads mirror $TODAY: VERIFIED.")
else
  problems+=("Uploads were not mirrored and verified today.")
fi

free=$(remote_free_mb || true)
if [ -z "$free" ]; then
  info+=("Remote free space: not reported by the remote.")
elif [ "$free" -lt "$MIN_REMOTE_FREE_MB" ]; then
  problems+=("Remote free space is ${free} MB (minimum ${MIN_REMOTE_FREE_MB} MB).")
else
  info+=("Remote free space: ${free} MB.")
fi

marker=$(rc cat "$REMOTE/control/restore_ok.txt" 2>/dev/null | grep -m1 '^date=' | cut -d= -f2 || true)
if [ -z "$marker" ]; then
  info+=("No workstation restore test recorded yet — pruning must stay disabled until one succeeds.")
elif [ "$(age_days "$marker")" -gt "$RESTORE_MAX_AGE_DAYS" ]; then
  problems+=("Last successful restore test was $marker (older than $RESTORE_MAX_AGE_DAYS days).")
else
  info+=("Last successful restore test: $marker.")
fi

if [ -f "$SB_HOME/etc/PRUNE_ENABLED" ]; then info+=("Pruning: ENABLED."); else info+=("Pruning: disabled (nothing is deleted)."); fi
info+=("Local daily sets: $(find "$POD_ROOT" -mindepth 1 -maxdepth 1 -type d | wc -l), $(du -sh "$POD_ROOT" | cut -f1).")

report=$(printf 'SADMS backup health %s (%s)\n\nProblems: %s\n' "$TODAY" "$(hostname)" "${#problems[@]}"
         for p in "${problems[@]}"; do printf '  ! %s\n' "$p"; done
         printf '\nStatus:\n'; for i in "${info[@]}"; do printf '  - %s\n' "$i"; done)
printf '%s\n' "$report"

if [ "${1:-}" = "--digest" ]; then
  send_alert "Weekly summary: ${#problems[@]} problem(s)" "$report" || log "WARNING: digest e-mail not handed over"
fi
[ "${#problems[@]}" -eq 0 ] || exit 1
