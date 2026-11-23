# P28c shared helpers (sourced by the tools; never run on its own).
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PUB="$APP_ROOT/public_html"
SITE_URL="${SITE_URL:-https://sadms.shop}"
fail=0
ok() { if [ "$2" = "yes" ]; then echo "PASS  $1"; else echo "FAIL  $1"; fail=1; fi; }
h16() { sha256sum "$1" | cut -c1-16; }
NEW_FILES="src/Domain/TripReconciliationActionsService.php"
MODIFIED="src/Domain/DeliveryReturnService.php src/Domain/OrderService.php src/Domain/TripStockReconciliationService.php src/Http/Controllers/TripStockReconciliationController.php src/routes.php"
M13="2026_10_19_trip_shortages_losses_signoff"
OLD_INDEX="$(cut -c1-16 "$PKG/frontend/LIVE_INDEX_BEFORE.txt")"
NEW_INDEX="$(grep '  \./index.html$' "$PKG/frontend/UPLOAD_FILES.sha256" | cut -c1-16)"
# whole live src/ (PHP files) against an expected list; prints the number of differences
src_diff() { local a b n; a="$(mktemp)"; b="$(mktemp)"
  ( cd "$APP_ROOT" && find src -type f -name '*.php' | sort | xargs sha256sum ) | sed 's#  \./#  #' | sort -k2 > "$a"
  sed 's#  \./#  #' "$1" | sort -k2 > "$b"; n=$(diff "$a" "$b" | grep -c '^[<>]'); rm -f "$a" "$b"; echo "$n"; }
envval() { grep -E "^$1=" "$APP_ROOT/.env" | tail -1 | cut -d= -f2- | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e "s/^[\"']//" -e "s/[\"']\$//"; }
dbcnf() { local c; c="$(mktemp)"; { echo "[client]"; echo "host=$(envval DB_HOST)"; p="$(envval DB_PORT)"; [ -n "$p" ] && echo "port=$p"; echo "user=$(envval DB_USER)"; echo "password=$(envval DB_PASS)"; [ "${SIM_SKIP_SSL:-0}" = 1 ] && echo "skip-ssl"; } > "$c"; chmod 600 "$c"; echo "$c"; }
# P28c records (any) — the code/schema rollback refuses while one exists
P28C_RECORDS_SQL="SELECT (SELECT COUNT(*) FROM trip_return_shortages) + (SELECT COUNT(*) FROM trip_shortage_withdrawals) + (SELECT COUNT(*) FROM trip_loss_recoveries)
  + (SELECT COUNT(*) FROM damaged_goods_decisions) + (SELECT COUNT(*) FROM trip_reconciliation_signoffs) + (SELECT COUNT(*) FROM trip_reconciliation_corrections)
  + (SELECT COUNT(*) FROM delivery_rejection_returns WHERE shortage_id IS NOT NULL OR correction_movement_id IS NOT NULL)
  + (SELECT COUNT(*) FROM stock_movements WHERE type = 'RETURN_CORRECTION') + (SELECT COUNT(*) FROM vehicle_plans WHERE stock_reconciled_at IS NOT NULL)"
http_get() { local tmp code; tmp="$(mktemp)"; code=$(curl -s -o "$tmp" -w '%{http_code}' --max-time 20 "$1"); echo "$code $(sha256sum "$tmp" | cut -d' ' -f1)"; rm -f "$tmp"; }
