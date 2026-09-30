#!/usr/bin/env bash
# SADMS backup — installer for the Hostinger account. NOT RUN YET: requires owner approval.
#
# Run from the unpacked package directory on the server:  bash install_on_server.sh
# Creates ~/sadms-backup/{bin,etc,state}, installs the job scripts, downloads rclone v1.75.1 (linux-amd64) and
# refuses it unless its SHA-256 equals the pinned value below. It does NOT: create the rclone remote (owner, interactive),
# add cron entries (hPanel), write secrets, touch the existing backup_pod.sh job, or delete anything.
set -euo pipefail

RCLONE_VERSION="v1.75.1"
RCLONE_ZIP_SHA256="982b5aa772841168f8e380f139e9e787b2a105403e32b94da8676a0e1c0a13ab"   # rclone-v1.75.1-linux-amd64.zip, from downloads.rclone.org/v1.75.1/SHA256SUMS

SRC="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)/sadms-backup"
DST="$HOME/sadms-backup"

[ "$(uname -m)" = "x86_64" ] || { echo "expected x86_64, got $(uname -m)"; exit 1; }
[ -d "$SRC/bin" ] || { echo "package files not found at $SRC"; exit 1; }

mkdir -p "$DST/bin" "$DST/etc" "$DST/state"
chmod 700 "$DST" "$DST/bin" "$DST/etc" "$DST/state"
for f in common.sh run_job.sh offsite_sync.sh backup_health.sh prune_backups.sh selftest_versions.sh; do
  install -m 700 "$SRC/bin/$f" "$DST/bin/$f"
done
install -m 600 "$SRC/etc/backup.conf.example" "$DST/etc/backup.conf.example"
[ -f "$DST/etc/backup.conf" ] || install -m 600 "$SRC/etc/backup.conf.example" "$DST/etc/backup.conf"

if [ ! -x "$DST/bin/rclone" ]; then
  tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
  curl -fsSL -o "$tmp/r.zip" "https://downloads.rclone.org/$RCLONE_VERSION/rclone-$RCLONE_VERSION-linux-amd64.zip"
  echo "$RCLONE_ZIP_SHA256  $tmp/r.zip" | sha256sum -c - || { echo "rclone checksum MISMATCH — not installed"; exit 1; }
  (cd "$tmp" && unzip -q r.zip)
  install -m 700 "$tmp/rclone-$RCLONE_VERSION-linux-amd64/rclone" "$DST/bin/rclone"
fi
"$DST/bin/rclone" version | sed -n 1p   # sed reads all input: no SIGPIPE under pipefail (head -1 caused exit 141)

echo "Installed to $DST. Next: SETUP_CHECKLIST.md steps 3-6 (owner creates the remote, fills backup.conf, adds cron)."
echo "Pruning stays DISABLED: $DST/etc/PRUNE_ENABLED does not exist."
