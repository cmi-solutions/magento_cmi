#!/usr/bin/env bash
# Upgrade test from version 1.4.7 (cmi_cmiecom): removes version 2 and its data from a bench shop,
# installs 1.4.7 with 1.x settings and orders, then updates to the working tree as the README
# says (delete app/code/cmi/cmiecom, unzip 2.0.0, setup:upgrade) and checks the result.
# Usage: CMI_LEGACY_ZIP=/path/to/magento2.3_4_ecom_cmi_v1.4.7.zip tests/e2e/upgrade.sh m246
set -euo pipefail
export MSYS_NO_PATHCONV=1
service="${1:-m246}"
zip="${CMI_LEGACY_ZIP:?set CMI_LEGACY_ZIP to the 1.4.7 package (it holds cmi/cmiecom/...)}"
here="$(cd "$(dirname "$0")" && pwd)"
cd "$here"
container="$(docker compose ps -q "$service")"
case "$service" in m249) db=m249; host=mysql ;; m248) db=m248; host=mysql ;; *) db=m246; host=mariadb ;; esac
sql() { docker exec -i "$container" mysql --skip-ssl -h"$host" -uroot -proot "$db" -e "$1"; }

echo "--- remove version 2 and its data"
docker exec -u www-data "$container" sh -c 'cd /var/www/html && php bin/magento module:disable CMI_Payment -q 2>/dev/null || true; rm -rf app/code/CMI generated/code/CMI generated/metadata/*'
sql "DROP TABLE IF EXISTS cmi_transaction_log; DROP TABLE IF EXISTS cmi_transaction;
     DELETE FROM patch_list WHERE patch_name LIKE 'CMI%';
     DELETE FROM setup_module WHERE module IN ('CMI_Payment', 'cmi_cmiecom');
     DELETE FROM core_config_data WHERE path LIKE 'payment/cmiecom/%';
     DELETE FROM sales_order_status_state WHERE status LIKE 'cmi\\_%'; DELETE FROM sales_order_status WHERE status LIKE 'cmi\\_%';"
sql "ALTER TABLE sales_order_grid DROP COLUMN cmi_oid, DROP COLUMN cmi_state" 2>/dev/null || true

echo "--- install 1.4.7"
docker exec -i "$container" sh -c 'cat > /tmp/cmi-legacy.zip' < "$zip"
docker exec "$container" php -r '$z = new ZipArchive(); $z->open("/tmp/cmi-legacy.zip") === true && $z->extractTo("/var/www/html/app/code") or exit(1);'
docker exec "$container" chown -R www-data:www-data /var/www/html/app/code/cmi
docker exec -u www-data "$container" sh -c 'cd /var/www/html && php bin/magento module:enable cmi_cmiecom -q && php bin/magento setup:upgrade --keep-generated -q && php bin/magento cache:flush -q'
tar -cf - bootstrap.php upgrade-prepare.php upgrade-check.php | docker exec -i "$container" sh -c 'mkdir -p /cmi-tests && tar -C /cmi-tests -xf -'
docker exec -u www-data "$container" php /cmi-tests/upgrade-prepare.php

echo "--- update to 2.0.0 (working tree)"
docker exec "$container" rm -rf /var/www/html/app/code/cmi /var/www/html/generated/code/cmi
./deploy.sh "$service"
docker exec -u www-data "$container" php /cmi-tests/upgrade-check.php
