#!/usr/bin/env bash
# LOCAL ONLY: creates sim_prod_p29a (fresh clone of the fictional sim_prod_p28c, which is only READ) on sadms-p24-db and runs
# rehearse_P29a.sh in the PHP 8.2 container on that database server's network. Coordinate with other sessions first.
set -euo pipefail
RA="$HOME/Downloads/sfa-oms/.release-audit"; W="$RA/work/P29a_shop_selector_all_retailers"; R="$RA/release-packages"
docker exec sadms-p24-db sh -c 'mariadb -uroot -e "DROP DATABASE IF EXISTS sim_prod_p29a; CREATE DATABASE sim_prod_p29a CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" && mariadb-dump -uroot --single-transaction --routines --triggers --hex-blob sim_prod_p28c | mariadb -uroot sim_prod_p29a'
TMP="$(mktemp -d)"; rsync -aL "$RA/work/P27_ca_export_template_layout/tree/apps/api-php/vendor/" "$TMP/vendor/"
docker run --rm --network container:sadms-p24-db \
  -v "$R/P29A_SHOP_SELECTOR_ALL_RETAILERS_2026-10-23:/pkg:ro" -v "$R/P29_SHOP_ORDER_REPORT_2026-10-23:/pkg29:ro" \
  -v "$R/P28D_LOADING_CONFIRMATION_2026-10-22:/pkgd:ro" \
  -v "$R/P28C_TRIP_SHORTAGES_LOSSES_SIGNOFF_2026-10-19:/pkgc:ro" -v "$R/P28B1_TRIP_PRODUCT_STATUS_LABEL_2026-10-19:/pkgb1:ro" \
  -v "$R/P28B_TRIP_RETURNS_RECEIPTS_2026-10-14:/pkgb:ro" -v "$R/P28A_TRIP_RECONCILIATION_VIEW_2026-10-13:/pkga:ro" \
  -v "$RA/work/P27_ca_export_template_layout/candidate_dist:/p27dist:ro" \
  -v "$RA/work/P28c_shortage_loss_signoff/tree/apps/api-php/src:/src:ro" -v "$TMP/vendor:/vendor:ro" \
  -v "$RA/work/P25_access_control/tree/apps/api-php/public_html/index.php:/indexphp:ro" \
  -v "$W/package_tools_local/rehearse_P29a.sh:/rehearse.sh:ro" \
  sadms-php82-pdf:p22final bash /rehearse.sh
rc=$?; rm -rf "${TMP:?}"; exit $rc
