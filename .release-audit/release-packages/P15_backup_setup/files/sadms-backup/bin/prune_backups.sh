#!/usr/bin/env bash
# SADMS backup — retention. DISABLED until $SB_HOME/etc/PRUNE_ENABLED exists; dry run unless --apply.
#
# PRUNE_ENABLED is created by hand only after the first off-server set has been downloaded, decrypted and
# successfully restored on the workstation (workstation/restore_test.sh prints the exact line to put in it).
#
# What it may delete — nothing else, ever:
#   A. POD_ROOT/<YYYY-MM-DD>/ daily sets older than KEEP_LOCAL_DAYS, and only if ALL of these hold:
#      the set passes local verification, the ledger records THIS exact set (same file list) as VERIFIED off-site,
#      and a fresh `rclone cryptcheck` against the remote copy passes right now. The newest KEEP_LOCAL_DAYS verified
#      sets are always kept. Symlinks and anything resolving outside POD_ROOT are refused.
#   B. REMOTE/daily/<YYYY-MM-DD>/ older than KEEP_REMOTE_DAYS, except the first set of each month for
#      KEEP_REMOTE_MONTHS months; never leaves fewer than KEEP_REMOTE_DAYS sets.
#   C. REMOTE/uploads/versions/<YYYY-MM-DD>/ older than KEEP_UPLOAD_VERSIONS_DAYS.
#   Remote deletions go to the Google Drive trash (recoverable for about 30 days).
# Never touched: ~/sadms_release_backups, ~/backups/* other than POD_ROOT, domains/*/backups, public_html.bak_*,
# REMOTE/uploads/current (managed only by the mirror), REMOTE/control.

SB_BIN="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=common.sh
. "$SB_BIN/common.sh"

apply=0; [ "${1:-}" = "--apply" ] && apply=1

if [ ! -f "$SB_HOME/etc/PRUNE_ENABLED" ]; then
  log "Pruning is DISABLED ($SB_HOME/etc/PRUNE_ENABLED absent). Nothing deleted."
  exit 0
fi
[ "$apply" -eq 1 ] || log "DRY RUN — nothing will be deleted (pass --apply)."

pod_real="$(realpath -e "$POD_ROOT")"
case "$pod_real" in
  */sadms_release_backups*|"$HOME"|"$HOME/backups") die "POD_ROOT resolves to a protected location ($pod_real)";;
esac

act() { # description, command...
  local what="$1"; shift
  if [ "$apply" -eq 1 ]; then "$@" && log "deleted: $what" || { log "FAILED to delete: $what"; return 1; }
  else log "would delete: $what"; fi
}

errors=0

# Lists go through plain temporary files, not process substitution: the hosting account has no /dev/fd, where
# <(...) fails. A remote listing that fails (other than "directory not found") counts as an error; nothing it would
# have listed is deleted.
LST="$STATE/.prune_list.tmp"; trap 'rm -f "$LST"' EXIT
rlist() { # remote-dir -> $LST (directory names); returns non-zero on a real listing failure
  local e=0; rc lsf --dirs-only "$1" > "$LST" 2>/dev/null || e=$?
  case "$e" in 0) return 0;; 3) : > "$LST"; return 0;; *) : > "$LST"; log "cannot list $1 (rclone exit $e)"; return 1;; esac
}

# --- A. local daily sets -------------------------------------------------------------------------------------------
find "$pod_real" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | LC_ALL=C sort -r > "$LST"
mapfile -t names < "$LST"
verified_kept=0
for name in "${names[@]}"; do
  is_date_name "$name" || continue
  d="$pod_real/$name"
  [ -L "$d" ] && { log "skip $name: symlink"; continue; }
  [ "$(dirname "$(realpath -e "$d")")" = "$pod_real" ] || { log "skip $name: resolves outside POD_ROOT"; continue; }
  sha=$(listing_sha "$d")
  if ! ledger_has daily "$name" "$sha"; then
    log "keep $name: not verified off-site"; continue
  fi
  if [ "$verified_kept" -lt "$KEEP_LOCAL_DAYS" ] || [ "$(age_days "$name")" -le "$KEEP_LOCAL_DAYS" ]; then
    verified_kept=$((verified_kept + 1)); continue
  fi
  if ! verify_local_set "$d" > /dev/null; then log "keep $name: fails local verification"; continue; fi
  if ! rc cryptcheck "$d" "$REMOTE/daily/$name" --exclude '.*' > /dev/null 2>&1; then
    log "keep $name: remote copy does not verify right now"; errors=$((errors + 1)); continue
  fi
  act "local set $d" rm -rf -- "$d" || errors=$((errors + 1))
done

# --- B. remote daily sets --------------------------------------------------------------------------------------------
rlist "$REMOTE/daily/" || errors=$((errors + 1))
tr -d '/' < "$LST" | LC_ALL=C sort > "$LST.s" && mv "$LST.s" "$LST"
mapfile -t rnames < "$LST"
declare -A first_of_month=()
for name in "${rnames[@]}"; do
  is_date_name "$name" || continue
  m="${name:0:7}"; [ -n "${first_of_month[$m]:-}" ] || first_of_month[$m]="$name"
done
total=${#rnames[@]}; removable=()
for name in "${rnames[@]}"; do
  is_date_name "$name" || continue
  age=$(age_days "$name")
  [ "$age" -le "$KEEP_REMOTE_DAYS" ] && continue
  m="${name:0:7}"
  months_old=$(( ( $(date -u -d "$TODAY" +%Y) * 12 + 10#$(date -u -d "$TODAY" +%m) ) - ( 10#${m:0:4} * 12 + 10#${m:5:2} ) ))
  if [ "${first_of_month[$m]}" = "$name" ] && [ "$months_old" -lt "$KEEP_REMOTE_MONTHS" ]; then continue; fi
  removable+=("$name")
done
if [ $(( total - ${#removable[@]} )) -lt "$KEEP_REMOTE_DAYS" ] && [ "${#removable[@]}" -gt 0 ]; then
  log "remote: would leave fewer than $KEEP_REMOTE_DAYS sets — remote daily pruning skipped this run"
else
  for name in "${removable[@]}"; do act "remote daily/$name" rc purge "$REMOTE/daily/$name" || errors=$((errors + 1)); done
fi

# --- C. remote uploads versions ------------------------------------------------------------------------------------
rlist "$REMOTE/uploads/versions/" || errors=$((errors + 1))
while IFS= read -r v; do
  v="${v%/}"; is_date_name "$v" || continue
  [ "$(age_days "$v")" -gt "$KEEP_UPLOAD_VERSIONS_DAYS" ] || continue
  act "remote uploads/versions/$v" rc purge "$REMOTE/uploads/versions/$v" || errors=$((errors + 1))
done < "$LST"

[ "$errors" -eq 0 ] || die "$errors retention step(s) failed or were refused — see above."
log "retention run complete"
