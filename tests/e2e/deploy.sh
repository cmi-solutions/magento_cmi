#!/usr/bin/env bash
# Copy the module into a bench shop (app/code/CMI/Payment), trust the mock CMI's HTTPS
# certificate, copy the bench scripts, and run Magento's setup:upgrade.
# Usage: tests/e2e/deploy.sh m2211|m2018
#   CMI_PACKAGE=path/to/cmi_magento_vX.Y.Z.zip  install that release zip, unpacked in Magento's root
#   (otherwise)                                  copy the working tree
set -euo pipefail
export MSYS_NO_PATHCONV=1
service="${1:?m2211 or m2018}"
here="$(cd "$(dirname "$0")" && pwd)"
root="$(cd "$here/../.." && pwd)"
cd "$here"
container="$(docker compose ps -q "$service")"

docker exec "$container" rm -rf /var/www/html/app/code/CMI/Payment
if [ -n "${CMI_PACKAGE:-}" ]; then
  # The zip holds app/code/CMI/Payment/...: it is unpacked in Magento's root folder.
  docker exec -i "$container" sh -c 'cat > /tmp/cmi-package.zip' < "$CMI_PACKAGE"
  docker exec "$container" php -r '$z = new ZipArchive(); if ($z->open("/tmp/cmi-package.zip") !== true || !$z->extractTo("/var/www/html")) { fwrite(STDERR, "cannot unpack the package\n"); exit(1); } echo "unpacked ", $z->numFiles, " entries\n";'
else
  tar -C "$root" --exclude=.git --exclude=tests --exclude=tools --exclude=docs --exclude=.github -cf - . \
    | docker exec -i "$container" sh -c 'mkdir -p /var/www/html/app/code/CMI/Payment && tar -C /var/www/html/app/code/CMI/Payment -xf -'
fi
docker exec "$container" chown -R www-data:www-data /var/www/html/app/code/CMI

# The mock's internal CA (Caddy), so the module's https:// API calls are verified for real.
docker exec "$container" sh -c 'cp /cmi-ca/caddy/pki/authorities/local/root.crt /usr/local/share/ca-certificates/cmi-test.crt && chmod 644 /usr/local/share/ca-certificates/cmi-test.crt && update-ca-certificates >/dev/null 2>&1 || true'

tar -C "$here" -cf - bootstrap.php configure.php harness.php security.php mock/signature.php admin-acl.php upgrade-prepare.php upgrade-check.php xml-check.php \
  | docker exec -i "$container" sh -c 'mkdir -p /cmi-tests && tar -C /cmi-tests -xf -'

# Generated code: generated/ since Magento 2.2, var/generation and var/di before.
docker exec -u www-data "$container" sh -c 'cd /var/www/html && php bin/magento module:enable CMI_Payment -q && php bin/magento setup:upgrade --keep-generated -q && rm -rf generated/code/CMI generated/metadata/* var/generation/CMI var/di/* var/view_preprocessed pub/static/frontend pub/static/adminhtml && php bin/magento cache:flush -q'
# Magento runs as www-data: anything a root command left in its writable folders would stop it
# from generating classes (factories, proxies) on the fly.
docker exec "$container" sh -c 'for d in generated var pub/static app/etc; do [ -d /var/www/html/$d ] && chown -R www-data:www-data /var/www/html/$d; done; true'
echo "deployed to $service"
