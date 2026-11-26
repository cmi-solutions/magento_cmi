# Magento Open Source for the test bench: PHP with Magento's extensions, Apache serving pub/,
# and Magento's code from GitHub (composer install from Packagist, no repo.magento.com keys).
ARG PHP_VERSION=8.4
FROM php:${PHP_VERSION}-apache

ARG MAGENTO_VERSION=2.4.8-p5
# Older Magento releases: their root Composer plugins predate Composer 2 ("--no-plugins").
ARG COMPOSER_FLAGS=""

# Only HTTPS leaves some networks: Debian's mirrors over https.
RUN sed -i 's#http://deb.debian.org#https://deb.debian.org#g' /etc/apt/sources.list.d/debian.sources 2>/dev/null || true; \
    sed -i 's#http://deb.debian.org#https://deb.debian.org#g; s#http://security.debian.org#https://security.debian.org#g' /etc/apt/sources.list 2>/dev/null || true; \
    apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev libxslt1-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev unzip default-mysql-client \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" bcmath gd intl pdo_mysql soap xsl zip sockets \
    && (docker-php-ext-install ftp || true) \
    && (php -m | grep -qi opcache || docker-php-ext-install opcache) \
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

RUN curl -fsSL https://getcomposer.org/download/latest-stable/composer.phar -o /usr/local/bin/composer && chmod +x /usr/local/bin/composer

# Magento's code without its tests (smaller image), then its dependencies.
RUN curl -fsSL "https://codeload.github.com/magento/magento2/tar.gz/refs/tags/${MAGENTO_VERSION}" | tar -xz --strip-components=1 -C /var/www/html \
    && rm -rf /var/www/html/dev/tests \
    && find /var/www/html/app/code -type d -name Test -prune -exec rm -rf {} + \
    && cd /var/www/html \
    && COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MEMORY_LIMIT=-1 composer install --no-dev --no-interaction --no-progress --prefer-dist $COMPOSER_FLAGS \
    && rm -rf /root/.composer/cache /root/.cache \
    && chown -R www-data:www-data /var/www/html

WORKDIR /var/www/html
