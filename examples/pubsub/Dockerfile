FROM php:8.5-cli

WORKDIR /app

COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
RUN apt-get update && apt-get install -y git unzip && rm -rf /var/lib/apt/lists/*
RUN install-php-extensions curl mbstring

# Install Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

COPY composer.json composer.lock ./
COPY src ./src
COPY examples/pubsub ./examples/pubsub

RUN composer install --no-dev --optimize-autoloader --no-interaction

CMD ["php", "examples/pubsub/publisher.php"]
