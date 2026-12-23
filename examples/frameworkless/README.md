# Plain-PHP Example

The smallest host for the SDK: [index.php](index.php) builds a `DaprAppHandler` with `DaprAppBuilder` and emits its
response with `SapiEmitter`. No framework, router or container is involved.

It registers:

- a `Counter` actor with its state,
- two topic subscriptions on the `pubsub` component, `orders` and the bulk-delivered `orders-bulk`,
- a `cron` input binding and a `nightly-report` job,
- a fallback handler for the app's own routes, which serves `GET /`.

## Running the example

Requirements: PHP 8.5, Composer and the [Dapr CLI](https://docs.dapr.io/getting-started/install-dapr-cli/), initialized
with `dapr init`.

From the repository root:

```bash
composer install
dapr run --app-id frameworkless --app-port 8080 --dapr-http-port 3500 -- \
  php -S 127.0.0.1:8080 examples/frameworkless/index.php
```

`dapr init` provides the `pubsub` and `statestore` components that the subscriptions and the actor need. The
sidecar logs show it discovering the subscriptions and the actor type. `curl -s localhost:8080/` responds from the
fallback handler, and `curl -s localhost:8080/dapr/config` shows the actor configuration the sidecar reads.

Without the Dapr CLI, `php -S 127.0.0.1:8080 examples/frameworkless/index.php` serves the same routes, so you can
inspect them with `curl`.
