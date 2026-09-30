#!/usr/bin/env bash
# SADMS backup — copy to the encrypted off-server remote and VERIFY every copy. Deletes nothing locally.
#
# 1. Daily DB + delivery-proof sets (made by the existing 21:30 backup_pod.sh, left untouched): every set in POD_ROOT
#    that is not yet verified off-site is checked locally (manifest status=SUCCESS, SHA-256, gzip -t), copied to
#    REMOTE/daily/<date>/, then verified with `rclone cryptcheck` (decrypted-content hashes vs the local files).
#    Only then is it recorded as VERIFIED in the ledger — the ledger is what pruning trusts.
# 2. Uploads: incremental encrypted mirror REMOTE/uploads/current/. Files changed or deleted on the server are moved
#    (not deleted) to REMOTE/uploads/versions/<date>/. A run that would remove more than UPLOADS_MAX_DELETE files
#    stops with an error instead (protects against mirroring an accidental mass deletion).
# 3. Records, for the restore test, what the verified mirror holds: control/uploads_state_latest.json (path + size
#    listing hash) and control/uploads_sha256_latest.txt (SHA-256 of every file verified in this run).
#
# Options (used only by selftest_versions.sh, which mirrors SYNTHETIC files through this same code):
#   --uploads-only          skip the daily sets
#   SB_UPLOADS_DIR=...      mirror this folder instead of UPLOADS_DIR
#   SB_UPLOADS_PREFIX=...   remote prefix instead of "uploads" (ledger kind / control names follow it)

SB_BIN="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=common.sh
. "$SB_BIN/common.sh"

UPLOADS_ONLY=0; [ "${1:-}" = "--uploads-only" ] && UPLOADS_ONLY=1
[ -n "${SB_UPLOADS_DIR:-}" ] && UPLOADS_DIR="$SB_UPLOADS_DIR"
PFX="${SB_UPLOADS_PREFIX:-uploads}"; CTRL="${PFX//\//_}"

exec 9> "$STATE/.offsite.lock"
if ! flock -n 9; then
  log "Another off-site run is still active; this invocation does nothing (the health check flags a stale run)."
  exit 0
fi

[ -x "$RCLONE_BIN" ] || die "rclone not found at $RCLONE_BIN"
[ -f "$RCLONE_CONFIG" ] || die "rclone config not found at $RCLONE_CONFIG"
[ -d "$POD_ROOT" ] || die "POD_ROOT $POD_ROOT does not exist"
[ -d "$UPLOADS_DIR" ] || die "UPLOADS_DIR $UPLOADS_DIR does not exist"

# --- free space on the remote (never assumed) ----------------------------------------------------------------------
pending_mb=$(( $(du -sm "$POD_ROOT" | cut -f1) + $(du -sm "$UPLOADS_DIR" | cut -f1) ))
free=$(remote_free_mb || true)
if [ -z "$free" ]; then
  log "WARNING: the remote does not report free space; continuing (upload errors will still fail the job)."
elif [ "$free" -lt $(( MIN_REMOTE_FREE_MB + pending_mb )) ]; then
  die "remote free space ${free} MB is below MIN_REMOTE_FREE_MB (${MIN_REMOTE_FREE_MB}) + worst-case upload (${pending_mb} MB). Nothing uploaded."
else
  log "remote free space: ${free} MB"
fi

failures=0

# --- 1. daily sets ---------------------------------------------------------------------------------------------------
sent=0
[ "$UPLOADS_ONLY" -eq 1 ] || for d in "$POD_ROOT"/*/; do
  d="${d%/}"; name="$(basename "$d")"
  is_date_name "$name" || continue
  [ -L "$d" ] && { log "skip $name: symlink"; continue; }
  # leave a set alone while it may still be written (the 21:30 job takes seconds; 10 minutes is ample)
  if [ $(( $(date +%s) - $(stat -c %Y "$d") )) -lt 600 ] && [ -z "${SB_TODAY:-}" ]; then
    log "skip $name: modified less than 10 minutes ago"; continue
  fi
  sha=$(listing_sha "$d")
  ledger_has daily "$name" "$sha" && continue
  [ "$sent" -lt "${MAX_SETS_PER_RUN:-40}" ] || { log "MAX_SETS_PER_RUN reached; the rest follow next run"; break; }
  if ! verify_local_set "$d"; then
    log "NOT uploaded: $name failed local verification"; failures=$((failures + 1)); continue
  fi
  files=$(find "$d" -maxdepth 1 -type f ! -name '.*' | wc -l); bytes=$(du -sb "$d" | cut -f1)
  if rc copy "$d" "$REMOTE/daily/$name" --exclude '.*' && rc cryptcheck "$d" "$REMOTE/daily/$name" --exclude '.*'; then
    ledger_add daily "$name" "$files" "$bytes" "$sha" VERIFIED
    log "daily $name: uploaded and verified ($files files, $bytes bytes)"
    sent=$((sent + 1))
  else
    ledger_add daily "$name" "$files" "$bytes" "$sha" FAILED
    log "daily $name: upload or verification FAILED"; failures=$((failures + 1))
  fi
done

# --- 2. uploads mirror -------------------------------------------------------------------------------------------------
# Guard BEFORE syncing (rclone's own --max-delete stops only part-way): count files that exist off-site but no longer
# on the server. More than UPLOADS_MAX_DELETE -> stop without changing the mirror, and alert.
# Plain temporary files, not process substitution: the hosting account has no /dev/fd, where <(...) fails silently.
# Fails CLOSED: if either listing cannot be made, nothing is mirrored.
local_list="$STATE/.${CTRL}_local.lst"; remote_list="$STATE/.${CTRL}_remote.lst"
(cd "$UPLOADS_DIR" && find . -type f -printf '%P\n') > "$local_list.u" || die "$PFX: cannot list $UPLOADS_DIR; nothing mirrored"
LC_ALL=C sort "$local_list.u" > "$local_list"
lrc=0; rc lsf -R --files-only "$REMOTE/$PFX/current" > "$remote_list.u" 2>/dev/null || lrc=$?
case "$lrc" in
  0) ;;
  3) # rclone exit 3 = "directory not found". Accepted as an empty mirror ONLY before the first verified mirror:
     # rclone also reports some unreadable folders this way (seen on the host), so afterwards it must stop.
     if [ -f "$LEDGER" ] && awk -F'\t' -v k="$CTRL" '$2==k && $7=="VERIFIED" {f=1} END {exit !f}' "$LEDGER"; then
       die "$PFX: the off-site mirror was verified before but now reports 'not found'; nothing mirrored"
     fi
     : > "$remote_list.u";;
  *) die "$PFX: cannot list the off-site mirror (rclone exit $lrc); nothing mirrored";;
esac
LC_ALL=C sort "$remote_list.u" > "$remote_list"
gone=$(LC_ALL=C comm -13 "$local_list" "$remote_list" | grep -c . || true)
rm -f "$local_list" "$local_list.u" "$remote_list" "$remote_list.u"
[[ "$gone" =~ ^[0-9]+$ ]] || die "$PFX: could not count files missing on the server; nothing mirrored"
t0=$(date +%s.%N)   # sub-second: a file saved just before the sync is not mistaken for one changed during it
if [ "$gone" -gt "$UPLOADS_MAX_DELETE" ]; then
  ledger_add "$CTRL" "$TODAY" 0 0 "-" FAILED
  log "$PFX: STOPPED — $gone files are off-site but missing on the server (limit UPLOADS_MAX_DELETE=$UPLOADS_MAX_DELETE)."
  log "$PFX: the mirror was not changed. Check the folder; if the removals are intended, raise the limit for one run."
  failures=$((failures + 1))
elif rc sync "$UPLOADS_DIR" "$REMOTE/$PFX/current" --backup-dir "$REMOTE/$PFX/versions/$TODAY"; then
  # Content manifest: SHA-256 of every file not modified since this sync started; EXACTLY those files are then verified
  # against the encrypted copy (cryptcheck), so each recorded hash is the hash of the off-site content. Files changed
  # during the run are left for the next run.
  (cd "$UPLOADS_DIR" && find . -type f ! -newermt "@$t0" -printf '%P\n' | LC_ALL=C sort) > "$STATE/${CTRL}_files.txt"
  (cd "$UPLOADS_DIR" && tr '\n' '\0' < "$STATE/${CTRL}_files.txt" | xargs -0 -r sha256sum) > "$STATE/${CTRL}_sha256_latest.txt"
  if rc cryptcheck "$UPLOADS_DIR" "$REMOTE/$PFX/current" --one-way --files-from "$STATE/${CTRL}_files.txt"; then
    listing=$(rc lsf -R --files-only --format sp "$REMOTE/$PFX/current" | LC_ALL=C sort)
    count=$(printf '%s\n' "$listing" | grep -c . || true)
    bytes=$(printf '%s\n' "$listing" | awk -F';' '{s += $1} END {printf "%d", s}')
    lsha=$(printf '%s\n' "$listing" | sha256sum | cut -d' ' -f1)
    hashed=$(grep -c . "$STATE/${CTRL}_sha256_latest.txt" || true)
    printf '{"date":"%s","count":%s,"bytes":%s,"listing_sha256":"%s","content_hashed":%s}\n' \
      "$TODAY" "$count" "$bytes" "$lsha" "$hashed" > "$STATE/${CTRL}_state_latest.json"
    rc copyto "$STATE/${CTRL}_sha256_latest.txt" "$REMOTE/control/${CTRL}_sha256_latest.txt"
    rc copyto "$STATE/${CTRL}_sha256_latest.txt" "$REMOTE/control/${CTRL}_sha256_$TODAY.txt"
    rc copyto "$STATE/${CTRL}_state_latest.json" "$REMOTE/control/${CTRL}_state_latest.json"
    rc copyto "$STATE/${CTRL}_state_latest.json" "$REMOTE/control/${CTRL}_state_$TODAY.json"
    ledger_add "$CTRL" "$TODAY" "$count" "$bytes" "${lsha:0:16}" VERIFIED
    log "$PFX: mirrored and verified ($count files, $bytes bytes; $hashed content hashes recorded)"
  else
    ledger_add "$CTRL" "$TODAY" 0 0 "-" FAILED
    log "$PFX: verification FAILED"; failures=$((failures + 1))
  fi
else
  ledger_add "$CTRL" "$TODAY" 0 0 "-" FAILED
  log "$PFX: sync FAILED"
  failures=$((failures + 1))
fi

[ "$failures" -eq 0 ] || die "$failures step(s) failed — see above. Nothing was deleted."
log "off-site run complete"
