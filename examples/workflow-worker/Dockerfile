FROM dunglas/frankenphp:1-php8.3-alpine

# Install system dependencies
RUN apk add --no-cache \
    autoconf \
    build-base \
    git \
    linux-headers \
    bash

# Install gRPC extension
RUN pecl install grpc \
    && docker-php-ext-enable grpc

# Install protobuf extension
RUN pecl install protobuf \
    && docker-php-ext-enable protobuf

WORKDIR /app

# Copy composer files
COPY composer.json composer.lock* ./

# Install dependencies
RUN composer install --no-dev --optimize-autoloader --no-scripts

# Source code is mounted at runtime via docker-compose volumes

# Health check
HEALTHCHECK --interval=30s --timeout=3s --start-period=5s --retries=3 \
    CMD frankenphp worker:status || exit 1

# Run FrankenPHP in worker mode
CMD ["frankenphp", "worker", "./examples/workflow-worker/worker.php"]
