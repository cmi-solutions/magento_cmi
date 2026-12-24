#!/usr/bin/env bash
# Deploy the module to the bench shops, configure it against the mock CMI and run the scenarios.
# Usage: tests/e2e/run.sh [m2211] [m2018]   (default: both; the bench must be up and installed)
set -uo pipefail
export MSYS_NO_PATHCONV=1
here="$(cd "$(dirname "$0")" && pwd)"
cd "$here"
status=0
shops=("$@")
[ ${#shops[@]} -eq 0 ] && shops=(m2211 m2018)
for name in "${shops[@]}"; do
  echo "=== $name"
  ./deploy.sh "$name" || { status=1; continue; }
  # The module's XML against this Magento's schemas (an invalid acl.xml blocks every admin sign-in).
  docker compose exec -T -u www-data "$name" php /cmi-tests/xml-check.php /var/www/html/app/code/CMI/Payment || status=1
  docker compose exec -T -u www-data "$name" php /cmi-tests/configure.php || { status=1; continue; }
  docker compose exec -T -u www-data "$name" php /cmi-tests/harness.php || status=1
done
exit $status
