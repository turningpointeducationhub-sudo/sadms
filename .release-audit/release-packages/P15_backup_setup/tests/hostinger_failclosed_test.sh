#!/usr/bin/env bash
# Hostinger fail-closed test for the photo-mirror safety check. ISOLATED: own SB_HOME, own backup.conf, own ledger,
# synthetic files, and a crypt remote on this account's own disk (no Google Drive, no live photos, no real ledger).
set -uo pipefail
id="fc$(date -u +%Y%m%dT%H%M%SZ)"
TH="$HOME/sadms-backup-failclosed-test/$id"; mkdir -p "$TH/bin" "$TH/etc" "$TH/pod" "$TH/photos" "$TH/remote" "$TH/oldbin"
chmod -R 700 "$HOME/sadms-backup-failclosed-test"
cp ~/sadms-backup/bin/offsite_sync.sh ~/sadms-backup/bin/common.sh "$TH/bin/"
cp ~/sadms-backup/backup_pre_devfd_*/offsite_sync.sh "$TH/oldbin/"; cp ~/sadms-backup/bin/common.sh "$TH/oldbin/"
ln -s ~/sadms-backup/bin/rclone "$TH/bin/rclone"; ln -s ~/sadms-backup/bin/rclone "$TH/oldbin/rclone"
R=~/sadms-backup/bin/rclone
pw=$(head -c 24 /dev/urandom | base64 | tr -dc A-Za-z0-9)
printf '[t]\ntype = local\n[tc]\ntype = crypt\nremote = t:%s/remote\nfilename_encryption = standard\ndirectory_name_encryption = true\npassword = %s\n' "$TH" "$($R obscure "$pw")" > "$TH/etc/rclone.conf"
cat > "$TH/etc/backup.conf" <<EOF
POD_ROOT="$TH/pod"
UPLOADS_DIR="$TH/photos"
REMOTE="tc:"
ALERT_TO=""; ALERT_FROM=""; HC_OFFSITE_URL=""
UPLOADS_MAX_DELETE=50
MIN_REMOTE_FREE_MB=1
MAX_SETS_PER_RUN=40
RCLONE_EXTRA_FLAGS="--transfers 4 --checkers 8"
EOF
chmod 600 "$TH/etc/"*
export SB_HOME="$TH"; unset RCLONE_CONFIG
mk() { mkdir -p "$TH/photos/2026/09"; for i in $(seq -w 1 60); do { printf 'SYNTHETIC %s %s\n' "$id" "$i"; head -c 2048 /dev/urandom; } > "$TH/photos/2026/09/p$i.jpg"; done; }
cnt() { RCLONE_CONFIG="$TH/etc/rclone.conf" $R lsf -R --files-only "tc:$1" 2>/dev/null | grep -c . ; }
pass=0; fail=0; ck() { if eval "$2"; then echo "PASS: $1"; pass=$((pass+1)); else echo "FAIL: $1"; fail=$((fail+1)); fi; }
run() { bash "$1/offsite_sync.sh" --uploads-only > "$TH/$2.log" 2>&1; echo $?; }

echo "host: $(hostname)  /dev/fd present: $([ -e /dev/fd ] && echo yes || echo NO)  test id: $id"
ck "T0 this host has no /dev/fd (the condition that broke the old check)" "[ ! -e /dev/fd ]"

mk
rc1=$(run "$TH/bin" t1)
ck "T1 first run on an empty mirror (rclone exit 3 = not found) mirrors + verifies all 60" "[ $rc1 = 0 ] && grep -q 'mirrored and verified (60 files' $TH/t1.log && [ \$(cnt uploads/current) = 60 ]"
ck "T1 no /dev/fd error in the log" "! grep -q '/dev/fd' $TH/t1.log"

# T2: 55 of 60 files vanish (> UPLOADS_MAX_DELETE=50)
mkdir -p "$TH/hold"; for i in $(seq -w 1 55); do mv "$TH/photos/2026/09/p$i.jpg" "$TH/hold/"; done
rc2=$(run "$TH/bin" t2)
ck "T2 FIXED script: 55 missing > 50 -> run STOPS (non-zero) and reports it" "[ $rc2 != 0 ] && grep -q 'STOPPED — 55 files are off-site but missing' $TH/t2.log"
ck "T2 mirror unchanged: still 60 in current, nothing moved to versions" "[ \$(cnt uploads/current) = 60 ] && [ \$(cnt uploads/versions) = 0 ]"
ck "T2 ledger records FAILED" "tail -1 $TH/state/offsite_ledger.tsv | grep -q FAILED"

# T2-old: the same situation through the OLD script (on a copy of the mirror state) must show the bypass
rc2o=$(run "$TH/oldbin" t2old)
ck "T2-old OLD script on this host: the guard is bypassed (/dev/fd error, mirror changed) — proves the test discriminates" "grep -q '/dev/fd' $TH/t2old.log && [ \$(cnt uploads/current) = 5 ] && [ \$(cnt uploads/versions) = 55 ]"
# put the mirror back to the full 60 for the next cases (restore from versions, as a real recovery would)
for i in $(seq -w 1 55); do mv "$TH/hold/p$i.jpg" "$TH/photos/2026/09/"; done
rc2r=$(run "$TH/bin" t2r)
ck "T2 after restoring the photos the fixed script re-mirrors all 60" "[ $rc2r = 0 ] && [ \$(cnt uploads/current) = 60 ]"

# T3: off-site listing fails with a real error (not 'not found') -> fail closed
enc_current=$(RCLONE_CONFIG="$TH/etc/rclone.conf" $R backend encode tc: uploads)   # encrypted name of 'uploads'
[ -d "$TH/remote/$enc_current" ] || { echo "FAIL: cannot locate the encrypted uploads folder"; exit 1; }
chmod 000 "$TH/remote/${enc_current%/}"
rc3=$(run "$TH/bin" t3)
chmod 700 "$TH/remote/${enc_current%/}"
ck "T3 unreadable off-site mirror -> run STOPS at the check with 'nothing mirrored' (fails closed; no sync attempted)" "[ $rc3 != 0 ] && grep -qE '(cannot list the off-site mirror|verified before but now reports .not found.); nothing mirrored' $TH/t3.log && ! grep -q 'Failed to copy' $TH/t3.log"
ck "T3 mirror unchanged after the failed run" "[ \$(cnt uploads/current) = 60 ]"
mv "$TH/remote/$enc_current" "$TH/remote_hidden"
rc3b=$(run "$TH/bin" t3b)
ck "T3b verified mirror missing entirely -> STOPS; nothing re-uploaded" "[ $rc3b != 0 ] && grep -q 'verified before but now reports .not found.; nothing mirrored' $TH/t3b.log && [ ! -e $TH/remote/$enc_current ]"
mv "$TH/remote_hidden" "$TH/remote/$enc_current"

# T4: normal small change: replace 1, delete 2 (< 50) -> proceeds; old copies kept under versions/<date>
old=$(sha256sum "$TH/photos/2026/09/p01.jpg" | cut -d' ' -f1); d2=$(sha256sum "$TH/photos/2026/09/p02.jpg" | cut -d' ' -f1)
sleep 1; { printf 'SYNTHETIC %s 01 v2\n' "$id"; head -c 999 /dev/urandom; } > "$TH/photos/2026/09/p01.jpg"; rm -f "$TH/photos/2026/09/p02.jpg" "$TH/photos/2026/09/p03.jpg"
rc4=$(run "$TH/bin" t4)
today=$(date -u +%F)
got_old=$(RCLONE_CONFIG="$TH/etc/rclone.conf" $R cat "tc:uploads/versions/$today/2026/09/p01.jpg" | sha256sum | cut -d' ' -f1)
got_d2=$(RCLONE_CONFIG="$TH/etc/rclone.conf" $R cat "tc:uploads/versions/$today/2026/09/p02.jpg" | sha256sum | cut -d' ' -f1)
ck "T4 small change (3 < 50) proceeds and verifies 58 current files" "[ $rc4 = 0 ] && [ \$(cnt uploads/current) = 58 ]"
ck "T4 older version of the replaced photo and the deleted photo recoverable byte-for-byte" "[ '$got_old' = '$old' ] && [ '$got_d2' = '$d2' ]"

ck "live setup untouched: PRUNE_ENABLED absent, no cron lines" "[ ! -e ~/sadms-backup/etc/PRUNE_ENABLED ] && [ \$(crontab -l 2>/dev/null | grep -c sadms-backup) = 0 ]"
echo; echo "$pass passed, $fail failed  (logs: $TH)"
