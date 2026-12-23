# Quickstart

[index.php](index.php) is a whole app in one file. `POST /order` saves an order and publishes an event, and the app receives the
event and reads the order again.

```bash
PHP_CLI_SERVER_WORKERS=8 dapr run --app-id quickstart --app-port 8080 -- php -S 127.0.0.1:8080 examples/quickstart/index.php
```

In another terminal, call the app directly, and then through Dapr as another app would:

```bash
curl -X POST localhost:8080/order -H 'Content-Type: application/json' -d '{"item":"book"}'
dapr invoke --app-id quickstart --method order --data '{"item":"pen"}'
```

The first terminal prints `received order` with the saved order. [Your first Dapr app](../../docs/getting-started.md) explains
the parts.
