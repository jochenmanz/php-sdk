# Build context: the repository root.
FROM php:8.5-cli

COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions curl grpc mbstring pcntl zip

COPY --from=composer:latest /usr/bin/composer /usr/bin/composer
COPY composer.json /sdk/composer.json
COPY src /sdk/src

WORKDIR /app
COPY examples/workflow-worker/composer.json ./
RUN composer install --no-dev --optimize-autoloader --no-interaction
COPY examples/workflow-worker ./examples/workflow-worker

CMD ["php", "examples/workflow-worker/worker.php"]
