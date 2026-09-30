#!/usr/bin/env bash
# P15 server-script tests. Run INSIDE a Linux container (Debian + PHP 8.2, like the host's GNU userland):
#   docker run --rm -v <pkg>:/pkg:ro -v <work>:/t sadms-php82 bash /pkg/tests/run_server_tests.sh
# <work>/bin/rclone = checksum-verified rclone for the container's arch; <work>/fixture/synthetic_db.sql.gz = a dump
# of a local TEST-FIXTURE database. Stand-ins: a local folder for Google Drive (same rclone crypt layer on top), a
# mail() capture instead of real e-mail, a local HTTP logger instead of Healthchecks.io. Nothing leaves the container.
set -uo pipefail
T=/t; PKG=/pkg
export HOME=$T/home
pass=0; fail=0
ok()  { echo "PASS: $1"; pass=$((pass + 1)); }
bad() { echo "FAIL: $1"; fail=$((fail + 1)); }
check() { if eval "$2"; then ok "$1"; else bad "$1"; fi; }

# The hosting account has NO /dev/fd, so bash process substitution <(...) / >(...) fails there (found 2026-09-29 in the
# first real run). Emulate that inside the throw-away test container, and forbid the construct in server scripts.
[ "$(id -u)" = 0 ] && [ -f /.dockerenv ] && rm -f /dev/fd
check "S0 like the host: no /dev/fd; server scripts use no process substitution" "[ ! -e /dev/fd ] && ! grep -nE '(<|>)\\(' $PKG/files/sadms-backup/bin/*.sh | grep -v '^[^:]*:[0-9]*:[[:space:]]*#'"

# The stand-in "Drive" lives on the container's own filesystem: Docker Desktop bind mounts keep only whole-second
# file times, which would make every file look modified (Google Drive keeps milliseconds; rclone compares at that).
RM=/var/tmp/remote
rm -rf "$HOME" "$RM" "$T/remote" "$T/mail" "$T/hc.log" "$T/hc_bodies.log" "$T/php.d"; mkdir -p "$HOME" "$RM" "$T/mail" "$T/php.d"
SB=$HOME/sadms-backup; mkdir -p "$SB/bin" "$SB/etc" "$SB/state"
cp "$PKG"/files/sadms-backup/bin/*.sh "$SB/bin/"; cp "$T/bin/rclone" "$SB/bin/rclone"; chmod 700 "$SB"/bin/*
R="$SB/bin/rclone"
export RCLONE_CONFIG="$SB/etc/rclone.conf"

# --- stand-ins -------------------------------------------------------------------------------------------------------
cat > "$T/capture_mail.sh" <<'EOF'
#!/bin/sh
cat > "/t/mail/$(date +%s%N).eml"
EOF
chmod +x "$T/capture_mail.sh"
echo "sendmail_path = /t/capture_mail.sh" > "$T/php.d/zz-mail.ini"
export PHP_INI_SCAN_DIR=":$T/php.d"
cat > "$T/hc_router.php" <<'EOF'
<?php file_put_contents('/t/hc.log', $_SERVER['REQUEST_URI'] . "\n", FILE_APPEND);
file_put_contents('/t/hc_bodies.log', $_SERVER['REQUEST_URI'] . ' ' . file_get_contents('php://input') . "\n", FILE_APPEND); echo 'OK';
EOF
php -S 127.0.0.1:8999 "$T/hc_router.php" >/dev/null 2>&1 & HCPID=$!
trap 'kill $HCPID 2>/dev/null' EXIT
sleep 0.5

# --- rclone remote: local folder standing in for Drive, with the real crypt layer; passwords = "recorded" test ones --
cat > "$SB/etc/rclone.conf" <<EOF
[gdrive]
type = local

[sadms-crypt]
type = crypt
remote = gdrive:$RM/SADMS-backups
filename_encryption = standard
directory_name_encryption = true
password = $("$R" obscure 'recorded-test-password-1')
password2 = $("$R" obscure 'recorded-test-password-2')
EOF
chmod 600 "$SB/etc/rclone.conf"

sed -e 's|^ALERT_TO=.*|ALERT_TO="owner@example.test"|' -e 's|^ALERT_FROM=.*|ALERT_FROM="alerts@sadms.test"|' \
    -e 's|^HC_OFFSITE_URL=.*|HC_OFFSITE_URL="http://127.0.0.1:8999/hc-offsite"|' \
    -e 's|^HC_HEALTH_URL=.*|HC_HEALTH_URL="http://127.0.0.1:8999/hc-health"|' \
    -e 's|^MIN_REMOTE_FREE_MB=.*|MIN_REMOTE_FREE_MB=10|' \
    "$PKG/files/sadms-backup/etc/backup.conf.example" > "$SB/etc/backup.conf"
chmod 600 "$SB/etc/backup.conf"
. "$SB/etc/backup.conf"   # for POD_ROOT / UPLOADS_DIR in the tests

# --- fixtures ----------------------------------------------------------------------------------------------------------
make_set() { # date [corrupt]
  local d="$POD_ROOT/$1" ts; ts="$(echo "$1" | tr -d -)_213001"
  mkdir -p "$d/ev/pod_evidence"
  cp "$T/fixture/synthetic_db.sql.gz" "$d/sadms_db_$ts.sql.gz"
  printf 'SYNTHETIC-PROOF-%s' "$1" > "$d/ev/pod_evidence/a.jpg"; printf 'SYNTHETIC-PROOF-2' > "$d/ev/pod_evidence/b.jpg"
  tar -C "$d/ev" -czf "$d/pod_evidence_$ts.tar.gz" pod_evidence; rm -rf "$d/ev"
  printf 'script_version=6E4-v1\ndb_backup_filename=sadms_db_%s.sql.gz\ndb_backup_sha256=%s\nevidence_archive_filename=pod_evidence_%s.tar.gz\nevidence_archive_sha256=%s\nevidence_file_count=2\nstatus=SUCCESS\n' \
    "$ts" "$(sha256sum "$d/sadms_db_$ts.sql.gz" | cut -d' ' -f1)" "$ts" "$(sha256sum "$d/pod_evidence_$ts.tar.gz" | cut -d' ' -f1)" > "$d/manifest_$ts.txt"
}
mkdir -p "$POD_ROOT" "$UPLOADS_DIR/2026/09" "$UPLOADS_DIR/attendance"
d=2026-09-26; while [ "$d" != 2026-11-16 ]; do make_set "$d"; d=$(date -u -d "$d + 1 day" +%F); done
for i in $(seq 1 60); do head -c 2048 /dev/urandom > "$UPLOADS_DIR/2026/09/p$i.jpg"; printf 'SYNTHETIC-PHOTO-%s' "$i" > "$UPLOADS_DIR/attendance/a$i.jpg"; done
mkdir -p "$HOME/sadms_release_backups/pre_p14_x" "$HOME/backups/some_deploy_backup"
echo keep > "$HOME/sadms_release_backups/pre_p14_x/db.sql.gz"; echo keep > "$HOME/backups/some_deploy_backup/file"
protected_sum() { find "$HOME/sadms_release_backups" "$HOME/backups/some_deploy_backup" -type f -exec sha256sum {} + | sort | sha256sum; }
PROT0="$(protected_sum)"
nmail() { find "$T/mail" -type f | wc -l; }
lastmail() { ls -t "$T"/mail/* 2>/dev/null | head -1 | xargs cat 2>/dev/null; }
verified() { awk -F'\t' -v k="$1" '$2==k && $7=="VERIFIED"' "$SB/state/offsite_ledger.tsv" | wc -l; }
RJ="$SB/bin/run_job.sh"
export SB_TODAY=2026-11-15
echo "fixtures: $(ls "$POD_ROOT" | wc -l) daily sets 2026-09-26..2026-11-15, $(find "$UPLOADS_DIR" -type f | wc -l) upload files"

# === S1 first off-site runs (backfill limited to MAX_SETS_PER_RUN=40) =================================================
"$RJ" offsite HC_OFFSITE_URL "$SB/bin/offsite_sync.sh" > "$T/s1a.log" 2>&1; c1=$?
check "S1 first run succeeds" "[ $c1 -eq 0 ]"
check "S1 first run verifies 40 daily sets (MAX_SETS_PER_RUN)" "[ $(verified daily) -eq 40 ]"
"$RJ" offsite HC_OFFSITE_URL "$SB/bin/offsite_sync.sh" > "$T/s1b.log" 2>&1; c2=$?
check "S1 second run succeeds and completes the backfill (51 verified)" "[ $c2 -eq 0 ] && [ $(verified daily) -eq 51 ]"
check "S1 uploads mirror verified" "[ $(verified uploads) -ge 1 ]"
check "S1 remote holds 120 upload files" "[ \"\$($R size sadms-crypt:uploads/current --json | php -r '\$j=json_decode(stream_get_contents(STDIN),true); echo \$j[\"count\"];')\" = 120 ]"
check "S1 nothing readable on the 'Drive': no plaintext names or content" "! grep -rqE 'SYNTHETIC|sadms_db|manifest_|pod_evidence' $RM && ! find $RM | grep -qE 'daily|uploads|2026'"
check "S1 monitor got start + success pings, no failure" "grep -qx '/hc-offsite/start' $T/hc.log && grep -qx '/hc-offsite' $T/hc.log && ! grep -q 'fail' $T/hc.log"
check "S1 no e-mail on success" "[ $(nmail) -eq 0 ]"

# === S1b photo content checksums recorded and true ======================================================================
"$R" cat sadms-crypt:control/uploads_sha256_latest.txt > "$T/manifest.txt" 2>/dev/null
check "S1b content manifest on the remote lists all 120 photos" "[ \$(grep -c . $T/manifest.txt) -eq 120 ]"
check "S1b every recorded hash equals the live file's SHA-256" "(cd $UPLOADS_DIR && sha256sum -c --status $T/manifest.txt)"

# === S2 health OK, digest =================================================================================================
"$RJ" health HC_HEALTH_URL "$SB/bin/backup_health.sh" > "$T/s2.log" 2>&1; c=$?
check "S2 health passes when everything ran" "[ $c -eq 0 ] && grep -q 'Problems: 0' $T/s2.log"
check "S2 health reports no restore test yet + pruning disabled" "grep -q 'No workstation restore test recorded yet' $T/s2.log && grep -q 'Pruning: disabled' $T/s2.log"
"$SB/bin/backup_health.sh" --digest > /dev/null 2>&1
check "S2 weekly digest e-mailed (subject + recipient)" "[ $(nmail) -eq 1 ] && lastmail | grep -q 'Weekly summary: 0 problem' && lastmail | grep -q 'owner@example.test'"

# === S3 idempotent ======================================================================================================
before=$(wc -l < "$SB/state/offsite_ledger.tsv")
"$RJ" offsite HC_OFFSITE_URL "$SB/bin/offsite_sync.sh" > "$T/s3.log" 2>&1
check "S3 rerun re-sends no daily set (only the uploads line is added)" "[ $(( $(wc -l < $SB/state/offsite_ledger.tsv) - before )) -eq 1 ]"

# === S4 jobs that never started (next day: no 21:30 set, no off-site run) ===============================================
m0=$(nmail)
SB_TODAY=2026-11-16 "$RJ" health HC_HEALTH_URL "$SB/bin/backup_health.sh" > "$T/s4.log" 2>&1; c=$?
check "S4 health fails the next day" "[ $c -ne 0 ]"
check "S4 detects the database job that never ran" "grep -q 'No database backup for 2026-11-16' $T/s4.log"
check "S4 detects the off-site job that never ran" "grep -q 'did not run today' $T/s4.log"
check "S4 failure e-mailed and monitor told 'fail'" "[ $(nmail) -eq $((m0 + 1)) ] && lastmail | grep -q 'FAILED: health' && grep -qx '/hc-health/fail' $T/hc.log"

# === S5 corrupted daily set is never uploaded =============================================================================
make_set 2026-11-16; f=$(ls "$POD_ROOT"/2026-11-16/sadms_db_*.sql.gz); printf 'x' >> "$f"
m0=$(nmail)
SB_TODAY=2026-11-16 "$RJ" offsite HC_OFFSITE_URL "$SB/bin/offsite_sync.sh" > "$T/s5.log" 2>&1; c=$?
check "S5 off-site run fails on a corrupted set" "[ $c -ne 0 ] && grep -q 'checksum mismatch' $T/s5.log"
check "S5 corrupted set not recorded as verified" "! awk -F'\t' '\$2==\"daily\" && \$3==\"2026-11-16\" && \$7==\"VERIFIED\"' $SB/state/offsite_ledger.tsv | grep -q ."
check "S5 uploads still mirrored in the same run" "awk -F'\t' '\$2==\"uploads\" && \$3==\"2026-11-16\" && \$7==\"VERIFIED\"' $SB/state/offsite_ledger.tsv | grep -q ."
check "S5 failure e-mailed" "[ $(nmail) -eq $((m0 + 1)) ] && lastmail | grep -q 'FAILED: offsite'"
rm -rf "$POD_ROOT/2026-11-16"

# === S6 accidental mass deletion of uploads is not mirrored ================================================================
mkdir -p "$T/held"; mv "$UPLOADS_DIR"/2026/09/p* "$T/held/"
"$SB/bin/offsite_sync.sh" > "$T/s6.log" 2>&1; c=$?
check "S6 run stops when >UPLOADS_MAX_DELETE files would go" "[ $c -ne 0 ] && grep -q 'STOPPED' $T/s6.log"
check "S6 remote mirror still has all 120 files" "[ \"\$($R size sadms-crypt:uploads/current --json | php -r '\$j=json_decode(stream_get_contents(STDIN),true); echo \$j[\"count\"];')\" = 120 ]"
mv "$T"/held/* "$UPLOADS_DIR/2026/09/"

# === S6b a changed upload is kept as a version, not lost ===================================================================
echo changed > "$UPLOADS_DIR/attendance/a1.jpg"
"$SB/bin/offsite_sync.sh" > "$T/s6b.log" 2>&1
check "S6b previous version of the changed file kept under uploads/versions/<date> — and ONLY that file (incremental)" "[ \"\$($R lsf -R --files-only sadms-crypt:uploads/versions/2026-11-15)\" = 'attendance/a1.jpg' ]"

# === S6c after a verified mirror, a 'not found' mirror is NOT treated as a first run (fails closed) =================
# On the host rclone reported an unreadable folder as exit 3 "not found"; only a never-verified mirror may be empty.
enc=$("$R" backend encode sadms-crypt: uploads); encdir=$(find "$RM" -maxdepth 3 -type d -name "$enc" | head -1)
mv "$encdir" "$T/hidden_uploads_mirror"
"$SB/bin/offsite_sync.sh" --uploads-only > "$T/s6c.log" 2>&1; c=$?
check "S6c verified mirror now 'not found' -> run stops, nothing re-uploaded" "[ $c -ne 0 ] && grep -q 'verified before but now reports .not found.; nothing mirrored' $T/s6c.log && [ ! -e \"$encdir\" ]"
mv "$T/hidden_uploads_mirror" "$encdir"

# === S7 not enough free space on the remote -> nothing uploaded =============================================================
before=$(wc -l < "$SB/state/offsite_ledger.tsv"); make_set 2026-11-17
sed -i 's/^MIN_REMOTE_FREE_MB=.*/MIN_REMOTE_FREE_MB=999999999/' "$SB/etc/backup.conf"
SB_TODAY=2026-11-17 "$SB/bin/offsite_sync.sh" > "$T/s7.log" 2>&1; c=$?
sed -i 's/^MIN_REMOTE_FREE_MB=.*/MIN_REMOTE_FREE_MB=10/' "$SB/etc/backup.conf"
check "S7 refuses to upload when the Drive is too full" "[ $c -ne 0 ] && grep -q 'below MIN_REMOTE_FREE_MB' $T/s7.log && [ $(wc -l < $SB/state/offsite_ledger.tsv) -eq $before ]"
rm -rf "$POD_ROOT/2026-11-17"

# === S8 retention disabled by default =====================================================================================
n0=$(ls "$POD_ROOT" | wc -l)
"$SB/bin/prune_backups.sh" --apply > "$T/s8.log" 2>&1; c=$?
check "S8 pruning disabled without PRUNE_ENABLED: exit 0, nothing deleted" "[ $c -eq 0 ] && grep -q 'DISABLED' $T/s8.log && [ $(ls $POD_ROOT | wc -l) -eq $n0 ]"

# === S9 retention enabled: dry run, then apply =============================================================================
echo "restore_TEST PASS" > "$SB/etc/PRUNE_ENABLED"
make_set 2026-09-20                                   # old but never verified off-site
ln -s "$HOME/sadms_release_backups/pre_p14_x" "$POD_ROOT/2026-09-21"   # hostile symlink named like a set
"$R" copyto "$T/fixture/synthetic_db.sql.gz" sadms-crypt:uploads/versions/2025-10-01/old.jpg
"$R" copyto "$T/fixture/synthetic_db.sql.gz" sadms-crypt:uploads/versions/2026-06-01/recent.jpg
# tamper with the remote copy of local candidate 2026-10-05 (flip bytes in one encrypted file)
pre_local=$(ls "$POD_ROOT" | wc -l); pre_remote=$("$R" lsf --dirs-only sadms-crypt:daily/ | wc -l)
"$SB/bin/prune_backups.sh" > "$T/s9dry.log" 2>&1
check "S9 dry run deletes nothing" "[ $(ls $POD_ROOT | wc -l) -eq $pre_local ] && [ $($R lsf --dirs-only sadms-crypt:daily/ | wc -l) -eq $pre_remote ] && grep -q 'would delete' $T/s9dry.log"
# tamper now: find 2026-10-05's encrypted folder via rclone's --crypt-show-mapping-free approach (decrypt listing)
encdir=$("$R" backend encode sadms-crypt: daily/2026-10-05 2>/dev/null)
if [ -n "$encdir" ] && [ -d "$RM/SADMS-backups/$encdir" ]; then
  victim=$(find "$RM/SADMS-backups/$encdir" -type f | head -1); printf 'XXXX' | dd of="$victim" bs=1 seek=100 conv=notrunc 2>/dev/null
  tampered=1
else tampered=0; fi
check "S9 test setup: remote copy of 2026-10-05 tampered" "[ $tampered -eq 1 ]"
m0=$(nmail)
"$RJ" prune HC_PRUNE_URL "$SB/bin/prune_backups.sh" --apply > "$T/s9.log" 2>&1; c=$?
check "S9 apply exits non-zero because one remote copy no longer verifies (and alerts)" "[ $c -ne 0 ] && [ $(nmail) -eq $((m0 + 1)) ] && grep -q 'keep 2026-10-05: remote copy does not verify' $T/s9.log"
check "S9 local: set with a bad remote copy is kept" "[ -d $POD_ROOT/2026-10-05 ]"
check "S9 local: verified sets older than 14 days deleted" "[ ! -d $POD_ROOT/2026-09-26 ] && [ ! -d $POD_ROOT/2026-10-31 ]"
check "S9 local: newest 14+ days kept (2026-11-01..11-15)" "[ \$(ls $POD_ROOT | grep -cE '^2026-11-(0[1-9]|1[0-5])$') -eq 15 ]"
check "S9 local: never-verified old set kept" "[ -d $POD_ROOT/2026-09-20 ]"
check "S9 local: symlink skipped and its target untouched" "[ -L $POD_ROOT/2026-09-21 ] && [ -f $HOME/sadms_release_backups/pre_p14_x/db.sql.gz ]"
check "S9 release/deployment backups untouched" "[ \"$PROT0\" = \"\$(protected_sum)\" ]"
rem=$("$R" lsf --dirs-only sadms-crypt:daily/ | tr -d '/')
check "S9 remote: last 35 days kept (2026-10-11..11-15)" "[ \$(echo \"$rem\" | awk '\$0>=\"2026-10-11\"' | wc -l) -eq 36 ]"
check "S9 remote: first set of each month kept (2026-09-26, 2026-10-01)" "echo \"$rem\" | grep -qx 2026-09-26 && echo \"$rem\" | grep -qx 2026-10-01"
check "S9 remote: other sets older than 35 days removed (2026-09-27, 2026-10-10)" "! echo \"$rem\" | grep -qx 2026-09-27 && ! echo \"$rem\" | grep -qx 2026-10-10"
check "S9 remote: upload versions older than 365 days removed, recent kept" "! $R lsf --dirs-only sadms-crypt:uploads/versions/ | grep -q 2025-10-01 && $R lsf --dirs-only sadms-crypt:uploads/versions/ | grep -q 2026-06-01"
check "S9 remote: uploads/current untouched (120 files)" "[ \"\$($R size sadms-crypt:uploads/current --json | php -r '\$j=json_decode(stream_get_contents(STDIN),true); echo \$j[\"count\"];')\" = 120 ]"

# === S11 synthetic version self-test (replaced + deleted photo recoverable from the older restore point) =============
led0=$(awk -F'\t' '$2=="uploads"' "$SB/state/offsite_ledger.tsv" | wc -l)
cp "$PKG/files/sadms-backup/bin/selftest_versions.sh" "$SB/bin/"; chmod 700 "$SB/bin/selftest_versions.sh"
before_uploads=$(find "$UPLOADS_DIR" -type f -exec sha256sum {} + | sort | sha256sum)
"$SB/bin/selftest_versions.sh" > "$T/s11.log" 2>&1; c=$?
check "S11 self-test passes on the remote (current = v2, older point has v1 and deleted B)" "[ $c -eq 0 ] && grep -q 'selftest .*: PASS' $T/s11.log && [ \$(grep -c '^\\[.*ok:' $T/s11.log) -eq 4 ]"
check "S11 live uploads untouched by the self-test" "[ \"$before_uploads\" = \"\$(find $UPLOADS_DIR -type f -exec sha256sum {} + | sort | sha256sum)\" ]"
check "S11 self-test does not count as the daily uploads verification" "[ \$(awk -F'\\t' '\$2==\"uploads\"' $SB/state/offsite_ledger.tsv | wc -l) -eq $led0 ]"
check "S11 local synthetic files removed, expected hashes published" "[ -z \"\$(ls -A $SB/selftest 2>/dev/null)\" ] && $R cat sadms-crypt:control/selftest_expected_latest.txt | grep -q '^server_result=PASS'"

# === S12 the monitor never receives log text or Drive figures (Google Limited Use) ==========================
check "S12 no ping body contains log lines, free space or file names" "! grep -qiE 'free space|MB|sadms_db|manifest|uploads:|daily ' $T/hc_bodies.log"

# === S10 a hung job is stopped and reported =================================================================================
m0=$(nmail)
sed -i 's/^JOB_TIMEOUT_SECONDS=.*/JOB_TIMEOUT_SECONDS=2/' "$SB/etc/backup.conf"
"$RJ" hang HC_OFFSITE_URL sleep 10 > "$T/s10.log" 2>&1; c=$?
sed -i 's/^JOB_TIMEOUT_SECONDS=.*/JOB_TIMEOUT_SECONDS=5400/' "$SB/etc/backup.conf"
check "S10 hung job stopped (exit 124) and e-mailed as timed out" "[ $c -eq 124 ] && lastmail | grep -q 'timed out'"

# export the stand-in Drive for the workstation restore test
cp -a "$RM" "$T/remote"
echo
echo "$pass passed, $fail failed"
[ "$fail" -eq 0 ]
