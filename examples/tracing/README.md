# Tracing

Two apps, one trace: [shop.php](shop.php) takes an order, asks [billing.php](billing.php) for the price, then saves the order and
publishes it at the same time. OpenTelemetry records what the apps do, and Dapr adds what the sidecars do.
`dapr init` has already started [Zipkin](https://zipkin.io), which shows the result.

```bash
composer install --working-dir examples/tracing
dapr run -f examples/tracing/dapr.yaml
```

In another terminal, place an order:

```bash
curl -X POST localhost:8080/order -H 'Content-Type: application/json' -d '{"item":"book"}'
```

Open <http://localhost:9411/zipkin/?serviceName=shop-app>, click **Run Query** and then **Show** on the trace `post /order`. The
longest bar inside `billing-app` is `calculate the price`, a span that `billing.php` creates itself.

`OTEL_PHP_AUTOLOAD_ENABLED` in [dapr.yaml](dapr.yaml) switches the spans on; the apps have no code for it. To send them to a
collector instead of Zipkin, see [Tracing](../../docs/integration.md#tracing).
