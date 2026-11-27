# Magento Open Source for the test bench: PHP with Magento's extensions, Apache serving pub/,
# and Magento's code from GitHub (composer install from Packagist, no repo.magento.com keys).
ARG PHP_VERSION=8.4
FROM php:${PHP_VERSION}-apache

ARG MAGENTO_VERSION=2.4.8-p5
# Older Magento releases: their root Composer plugins predate Composer 2 ("--no-plugins"), and
# Packagist no longer serves Composer 1. COMPOSER_PREPARE runs before the install, to move the lock
# file's Composer-only plugins to their Composer 2 releases (they don't change Magento's code).
ARG COMPOSER_FLAGS=""
ARG COMPOSER_PREPARE=""

# Only HTTPS leaves some networks: Debian's mirrors over https. Debian releases past their support
# (the older PHP images) are only on archive.debian.org; stretch (PHP 5.6 to 7.1 images before
# buster) has no VERSION_CODENAME, and its archive's signing keys have expired, so apt accepts its
# packages unsigned (test bench images only).
RUN sed -i 's#http://deb.debian.org#https://deb.debian.org#g' /etc/apt/sources.list.d/debian.sources 2>/dev/null || true; \
    sed -i 's#http://deb.debian.org#https://deb.debian.org#g; s#http://security.debian.org#https://security.debian.org#g' /etc/apt/sources.list 2>/dev/null || true; \
    . /etc/os-release; VERSION_CODENAME="${VERSION_CODENAME:-$(echo "$VERSION" | sed -n 's/.*(\(.*\)).*/\1/p')}"; \
    case "$VERSION_CODENAME" in \
      bullseye) printf 'deb http://archive.debian.org/debian bullseye main\ndeb http://archive.debian.org/debian bullseye-updates main\ndeb http://archive.debian.org/debian-security bullseye-security main\n' > /etc/apt/sources.list ;; \
      buster|stretch|jessie) printf 'deb http://archive.debian.org/debian %s main\ndeb http://archive.debian.org/debian-security %s/updates main\n' "$VERSION_CODENAME" "$VERSION_CODENAME" > /etc/apt/sources.list ;; \
    esac; \
    rm -f /etc/apt/sources.list.d/*.list; \
    echo 'Acquire::Check-Valid-Until "false";' > /etc/apt/apt.conf.d/99archive; \
    case "$VERSION_CODENAME" in stretch|jessie) \
      printf 'Acquire::AllowInsecureRepositories "true";\nAPT::Get::AllowUnauthenticated "true";\n' >> /etc/apt/apt.conf.d/99archive ;; \
    esac; \
    apt-get -o Acquire::Retries=5 update \
    && apt-get -o Acquire::Retries=5 install -y --no-install-recommends libicu-dev libxslt1-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev unzip default-mysql-client \
    && if php -r 'exit(PHP_VERSION_ID < 70400 ? 0 : 1);'; then docker-php-ext-configure gd --with-freetype-dir=/usr --with-jpeg-dir=/usr; else docker-php-ext-configure gd --with-freetype --with-jpeg; fi \
    && docker-php-ext-install -j"$(nproc)" bcmath gd intl pdo_mysql soap xsl zip sockets \
    && (docker-php-ext-install ftp || true) \
    && (php -m | grep -qi opcache || docker-php-ext-install opcache) \
    && if php -r 'exit(PHP_VERSION_ID < 70200 ? 0 : 1);'; then \
         apt-get -o Acquire::Retries=5 install -y --no-install-recommends libmcrypt-dev && docker-php-ext-install mcrypt; \
       fi \
    && rm -rf /var/lib/apt/lists/*

RUN { \
      echo 'memory_limit = 2G'; \
      echo 'max_execution_time = 1800'; \
      echo 'realpath_cache_size = 10M'; \
      echo 'opcache.memory_consumption = 256'; \
      echo 'opcache.max_accelerated_files = 60000'; \
      echo 'opcache.validate_timestamps = 1'; \
      echo 'date.timezone = Africa/Casablanca'; \
    } > /usr/local/etc/php/conf.d/magento.ini \
    && a2enmod rewrite headers \
    && sed -ri 's#DocumentRoot /var/www/html#DocumentRoot /var/www/html/pub#' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html>\n    AllowOverride All\n</Directory>\n' > /etc/apache2/conf-enabled/magento.conf

# Composer 2.3 and later need PHP 7.2.5: older PHP gets Composer 2.2 (LTS).
RUN if php -r 'exit(PHP_VERSION_ID < 70205 ? 0 : 1);'; then channel=latest-2.2.x; else channel=latest-stable; fi \
    && curl -fsSL "https://getcomposer.org/download/$channel/composer.phar" -o /usr/local/bin/composer && chmod +x /usr/local/bin/composer

COPY lock-plugins.php /usr/local/bin/lock-plugins.php

# Magento's code without its tests (smaller image), then its dependencies.
RUN curl -fsSL "https://codeload.github.com/magento/magento2/tar.gz/refs/tags/${MAGENTO_VERSION}" | tar -xz --strip-components=1 -C /var/www/html \
    && rm -rf /var/www/html/dev/tests \
    && find /var/www/html/app/code -type d -name Test -prune -exec rm -rf {} + \
    && cd /var/www/html \
    && if [ -n "$COMPOSER_PREPARE" ]; then COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MEMORY_LIMIT=-1 sh -ec "$COMPOSER_PREPARE"; fi \
    && COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MEMORY_LIMIT=-1 composer install --no-dev --no-interaction --no-progress --prefer-dist $COMPOSER_FLAGS \
    && rm -rf /root/.composer/cache /root/.cache \
    && chown -R www-data:www-data /var/www/html

WORKDIR /var/www/html
