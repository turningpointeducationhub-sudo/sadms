#!/usr/bin/env bash
# P22+P23 STEP 3 — APPLY MIGRATION M11 (only after STEP 1 = ALL PASS and STEP 2 printed a backup directory).
#   bash tools/3_apply_m11.sh
# Creates exactly four NEW tables (assistant_preferences, assistant_conversations, assistant_messages, assistant_usage);
# no existing table is altered and no row is written except the one schema_migrations ledger row. CREATE TABLE IF NOT
# EXISTS = safe to re-run. lock_wait_timeout=10: if a lock on `users` cannot be had in 10 s it stops instead of waiting.
# Credentials: read from .env into a temporary mode-600 options file (removed on exit); never echoed.
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
FILE="$PKG/migrations/2026_10_07_ask_sadms_assistant.sql"
EXPECT="5ea8906860c10a228cdf73d098908a03a53cf015a8a0322fe85885dbda0f5f92"
[ "$(sha256sum "$FILE" | cut -d' ' -f1)" = "$EXPECT" ] || { echo "REFUSED: migration file checksum mismatch" >&2; exit 2; }
envval() { grep -E "^$1=" "$APP_ROOT/.env" | tail -1 | cut -d= -f2- | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e "s/^[\"']//" -e "s/[\"']\$//"; }
DB_NAME="$(envval DB_NAME)"
umask 077; CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
{ echo "[client]"; echo "host=$(envval DB_HOST)"; p="$(envval DB_PORT)"; [ -n "$p" ] && echo "port=$p"; echo "user=$(envval DB_USER)"; echo "password=$(envval DB_PASS)"; [ "${SIM_SKIP_SSL:-0}" = 1 ] && echo "skip-ssl"; } > "$CNF"   # SIM_SKIP_SSL: local rehearsal only, never set on the server
CLIENT="$(command -v mariadb || command -v mysql)"
echo "applying M11 (${EXPECT:0:16}…) to $DB_NAME"
{ echo "SET SESSION lock_wait_timeout = 10;"; cat "$FILE";
  echo "INSERT INTO schema_migrations (filename, applied_at, verified_at, verified_via, notes)
        SELECT '2026_10_07_ask_sadms_assistant.sql', UTC_TIMESTAMP(3), UTC_TIMESTAMP(3),
               'production execution (lock_wait_timeout=10) + 3_apply_m11.sh post-check (P22+P23)', 'sha256 $EXPECT'
        FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM schema_migrations WHERE filename = '2026_10_07_ask_sadms_assistant.sql');"
} | "$CLIENT" --defaults-extra-file="$CNF" "$DB_NAME"
# Post-check (read-only)
"$CLIENT" --defaults-extra-file="$CNF" -N "$DB_NAME" -e "
  SELECT CONCAT('tables: ', COUNT(*)) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('assistant_preferences','assistant_conversations','assistant_messages','assistant_usage') AND engine = 'InnoDB' AND table_collation = 'utf8mb4_unicode_ci';
  SELECT CONCAT('foreign keys: ', COUNT(*)) FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE() AND constraint_name IN ('fk_assistant_preferences_user','fk_assistant_conversations_user','fk_assistant_messages_conversation');
  SELECT CONCAT('ledger rows for M11: ', COUNT(*)) FROM schema_migrations WHERE filename = '2026_10_07_ask_sadms_assistant.sql';
  SELECT CONCAT('ledger total: ', COUNT(*)) FROM schema_migrations;"
echo "EXPECTED: tables: 4 · foreign keys: 3 · ledger rows for M11: 1 · ledger total: 30"
