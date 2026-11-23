#!/usr/bin/env bash
# LOCAL ONLY. Own MariaDB 11.8 container sadms-p37-rehearsal-db (READ COMMITTED, production sql_mode) loaded from this work's own
# container sadms-p37-db (synthetic, from the production STRUCTURE dump + migrations; test data from test_vehicle_plan_p37.php is
# left in place) + a simulated 34-row ledger. No shared or sim_prod_* database is read or written.
set -euo pipefail
RA="$HOME/Downloads/sfa-oms/.release-audit"; W="$RA/work"; R="$RA/release-packages"; T="$W/P37_vehicle_plan_filters_invoices_vehicle_summary"
C=sadms-p37-rehearsal-db
docker rm -f $C >/dev/null 2>&1 || true
docker run -d --name $C -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 -e TZ=UTC mariadb:11.8 --transaction-isolation=READ-COMMITTED \
  --sql-mode=STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION >/dev/null
for i in $(seq 1 60); do docker exec $C mariadb -uroot -e 'select 1' >/dev/null 2>&1 && break; sleep 1; done; sleep 10; for i in $(seq 1 30); do docker exec $C mariadb -uroot -e 'select 1' >/dev/null 2>&1 && break; sleep 1; done
docker exec $C mariadb -uroot -e "CREATE DATABASE sim_p37_rehearsal CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
docker exec $C mariadb -uroot -e "CREATE USER 'sadms_app'@'%' IDENTIFIED BY 'Rehearsal-App-1'; GRANT ALL PRIVILEGES ON sim_p37_rehearsal.* TO 'sadms_app'@'%'"
docker exec sadms-p37-db mariadb-dump -uroot --single-transaction --skip-lock-tables --routines --triggers --hex-blob sadms_p37_vp_test </dev/null \
  | docker exec -i $C mariadb -uroot sim_p37_rehearsal
docker exec $C mariadb -uroot sim_p37_rehearsal -e "CREATE TABLE IF NOT EXISTS schema_migrations (filename VARCHAR(255) PRIMARY KEY, applied_at DATETIME(3) NOT NULL); DELETE FROM schema_migrations; INSERT INTO schema_migrations (filename, applied_at) SELECT CONCAT('sim_', seq), NOW(3) FROM seq_1_to_34"
TMP="$(mktemp -d)"; rsync -aL "$T/tree/apps/api-php/vendor/" "$TMP/vendor/"
set +e
docker run --rm --network container:$C \
  -v "$R/P37_VEHICLE_PLAN_FILTERS_INVOICES_VEHICLE_SUMMARY_2026-11-07:/pkg:ro" \
  -v "$T/baseline_tree_P36/apps/api-php/src:/src:ro" -v "$TMP/vendor:/vendor:ro" \
  -v "$T/baseline_tree_P36/apps/api-php/public_html/index.php:/indexphp:ro" \
  -v "$R/P36_CA_EXPORT_SALES_IMPORT_2026-11-02/frontend/dist:/p36dist:ro" \
  -v "$T/package_tools_local/rehearse_P37.sh:/rehearse.sh:ro" sadms-php82-pdf:p22final bash /rehearse.sh </dev/null
rc=$?; rm -rf "${TMP:?}"; docker rm -f $C >/dev/null; exit $rc
