FROM php:8.5-fpm AS base
COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
RUN apt-get update && apt-get install -y wget git unzip && apt-get clean
RUN install-php-extensions curl zip apcu pcntl grpc mbstring
WORKDIR /workspace

FROM base AS vendor
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer
COPY composer.json composer.json
COPY composer.lock composer.lock
# The autoload-dev classmap scans tests/, which this stage does not have; the autoloader is dumped once the source is copied.
RUN composer install -n --no-autoloader --no-scripts

FROM base AS config
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer
COPY --from=vendor /workspace/vendor vendor
COPY . /workspace
RUN composer dump-autoload -o -n

FROM config AS dev
RUN mv "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

FROM base AS vendor-prod
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer
COPY composer.json composer.json
COPY composer.lock composer.lock
RUN composer install --no-dev -n --no-autoloader --no-scripts

FROM base AS config-prod
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer
COPY --from=vendor-prod /workspace/vendor vendor
COPY . /workspace
RUN composer dump-autoload --no-dev -o -n

FROM config-prod AS production
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
