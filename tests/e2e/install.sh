#!/usr/bin/env bash
# Install Magento in a bench shop (first start only), without sample data and without a search
# engine (the search modules are disabled: checkout, orders and the admin don't need them).
# Usage: tests/e2e/install.sh m2211|m2018
set -euo pipefail
export MSYS_NO_PATHCONV=1
service="${1:?m2211 or m2018}"
here="$(cd "$(dirname "$0")" && pwd)"
cd "$here"
case "$service" in
  m2211) port=8097; db_host=mysql56 ;;
  m2018) port=8098; db_host=mysql56 ;;
  *) echo "unknown shop $service" >&2; exit 1 ;;
esac

if docker compose exec -T "$service" test -f app/etc/env.php; then
  echo "$service is already installed"
  exit 0
fi

# Modules left out: search engines (no OpenSearch in the bench) and two-factor authentication
# (the bench's admin logs in with a password only).
disabled="$(docker compose exec -T "$service" sh -c '
  { ls app/code/Magento; ls vendor/magento | sed -n "s/^module-//p" | sed -E "s/(^|-)([a-z])/\U\2/g"; } 2>/dev/null \
    | grep -E "^(Elasticsearch[0-9]*|OpenSearch|InventoryElasticsearch|TwoFactorAuth|AdminAdobeImsTwoFactorAuth)$" \
    | sed "s/^/Magento_/" | sort -u | paste -sd, -')"
echo "disabled modules: ${disabled:-none}"

# Magento 2.0 to 2.2: vendor/composer/installed.json in the format their Composer library reads.
docker compose exec -T -u www-data "$service" php < installed-v1.php

docker compose exec -T -u www-data "$service" php bin/magento setup:install \
  --base-url="http://localhost:$port/" \
  --db-host="$db_host" --db-name="$service" --db-user=root --db-password=root \
  --admin-firstname=Admin --admin-lastname=Bench --admin-email=admin@example.com \
  --admin-user=admin --admin-password=Test-admin-2026 \
  --backend-frontname=admin --language=fr_FR --currency=MAD --timezone=Africa/Casablanca \
  --use-rewrites=1 --cleanup-database ${disabled:+--disable-modules="$disabled"}

docker compose exec -T -u www-data "$service" php bin/magento deploy:mode:set developer
# Indexes updated on save (the bench has no cron), except the search index (no search engine).
docker compose exec -T -u www-data "$service" sh -c 'php bin/magento indexer:info | cut -d" " -f1 | grep -v catalogsearch_fulltext | xargs php bin/magento indexer:set-mode realtime'
echo "$service installed: http://localhost:$port/ (admin: http://localhost:$port/admin)"
