# Symfony

A small shop: [Cart](src/Actor/Cart.php) is an actor with the items of one customer,
[CartController](src/Controller/CartController.php) calls it and publishes an order, and
[OrderHandler](src/Handler/OrderHandler.php) receives the order and empties the cart.

Only three files connect Symfony to Dapr: [bundles.php](config/bundles.php), [routes/dapr.php](config/routes/dapr.php) and
[packages/dapr.yaml](config/packages/dapr.yaml).

Run it from this directory:

```bash
composer install
PHP_CLI_SERVER_WORKERS=16 dapr run --app-id symfony --app-port 8080 -- php -S 127.0.0.1:8080 -t public public/index.php
```

In another terminal:

```bash
curl -X POST localhost:8080/cart/ada/book
curl -X POST localhost:8080/cart/ada/pen
curl -X POST localhost:8080/order/ada
curl localhost:8080/cart/ada # empty again, once the event has arrived
```

See [Symfony](../../docs/integration.md#symfony) for all settings.
