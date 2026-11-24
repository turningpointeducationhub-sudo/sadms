#!/usr/bin/env bash
# P30 STEP 2 — BACKUP (verified): the live index.html (P32) and the public_html hash list. P30 writes no data, so no dump.
#   BK=$(bash tools/2_backup_before_release.sh)
set -euo pipefail
. "$(dirname "$0")/_p30.sh"
DIR="$HOME/sadms_release_backups/pre_p30_$(date -u +%Y%m%d_%H%M%SZ)"
umask 077; mkdir -p "$DIR"; chmod 700 "$DIR"
cp -p "$PUB/index.html" "$DIR/index.html.bak_before_p30"
[ "$(h16 "$DIR/index.html.bak_before_p30")" = "$OLD_INDEX" ] || { echo "REFUSED: live index.html is not the P32 build $OLD_INDEX…" >&2; exit 2; }
(cd "$PUB" && find . -path ./uploads -prune -o -type f -print0 | sort -z | xargs -0 sha256sum) > "$DIR/public_html_sha256_before.txt"
(cd "$DIR" && find . -type f ! -name BACKUP_SHA256SUMS -print0 | sort -z | xargs -0 sha256sum) > "$DIR/BACKUP_SHA256SUMS"
(cd "$DIR" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "backup does not verify" >&2; exit 3; }
echo "$DIR"
