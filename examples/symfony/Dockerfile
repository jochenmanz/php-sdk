# Build context: the repository root, so the example installs the SDK from this checkout.
FROM php:8.5-cli

COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
RUN apt-get update && apt-get install -y git unzip && rm -rf /var/lib/apt/lists/*
RUN install-php-extensions curl mbstring

COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

COPY composer.json /sdk/composer.json
COPY src /sdk/src

WORKDIR /app
COPY examples/symfony ./
RUN composer config repositories.sdk '{"type": "path", "url": "/sdk", "options": {"symlink": false}}' \
    && composer require --no-interaction --no-progress 'jochenmanz/dapr-php-sdk:*@dev' \
    && composer install --no-dev --optimize-autoloader --no-interaction

EXPOSE 8080

ENV PHP_CLI_SERVER_WORKERS=4
CMD ["php", "-S", "0.0.0.0:8080", "-t", "public/"]
