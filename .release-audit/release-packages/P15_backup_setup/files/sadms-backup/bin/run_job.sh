#!/usr/bin/env bash
# SADMS backup — job wrapper used by every new cron entry.
#
# Usage: run_job.sh <job-name> <monitor-url-variable> <command> [args...]
#   e.g. run_job.sh offsite HC_OFFSITE_URL ~/sadms-backup/bin/offsite_sync.sh
#
# Detects a FAILED job: non-zero exit or timeout -> e-mail + "fail" ping to the independent monitor.
# Detects a job that NEVER STARTS: the monitor receives no ping within its period + grace and alerts on its own
# (works even if this hosting account, its cron or its mail is down); backup_health.sh also flags a missing heartbeat.

SB_BIN="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=common.sh
. "$SB_BIN/common.sh"
set +e

name="${1:?job name}"; hcvar="${2:?monitor url variable}"; shift 2
hc="${!hcvar:-}"
out="$STATE/last_${name}.log"

hc_ping "$hc" /start
start=$(date -u +%s)
timeout "${JOB_TIMEOUT_SECONDS:-5400}" "$@" > "$out" 2>&1
code=$?
secs=$(( $(date -u +%s) - start ))
cat "$out"   # also lands in Hostinger's per-job cron log (~/.logs/cronjob_*)

if [ "$code" -eq 0 ]; then
  printf '%s ok %ss\n' "${TODAY}T$(date -u +%TZ)" "$secs" > "$STATE/heartbeat_$name"
  hc_ping "$hc" ""   # signal only: no log text leaves for the monitor (it may contain Drive storage figures)
  exit 0
fi

why="exit $code"; [ "$code" -eq 124 ] && why="timed out after ${JOB_TIMEOUT_SECONDS:-5400}s"
printf '%s fail %ss %s\n' "${TODAY}T$(date -u +%TZ)" "$secs" "$why" > "$STATE/heartbeat_$name"
hc_ping "$hc" /fail "job $name failed ($why)"   # no log text; details go only to the operator's alert e-mail
send_alert "FAILED: $name ($why)" "Job '$name' on $(hostname) failed ($why) at $(date -u +%FT%TZ).

Last lines of its log ($out):
$(tail -n 40 "$out")

No backup was deleted because of this failure." || log "WARNING: failure e-mail could not be handed to the mail system"
exit "$code"
