# Configuration Example

[worker.php](worker.php) prints the current values of two configuration keys and then every change to them, until it is
stopped.

`dapr init` starts the Redis container `dapr_redis`, which serves as the configuration store here. From the repository
root, set a value and start the worker with its sidecar:

```bash
docker exec dapr_redis redis-cli MSET greeting 'hello||1' discount '5||1'
dapr run --app-id configured --resources-path examples/configuration/components -- php examples/configuration/worker.php
```

In another terminal, change a value and delete the other. Redis stores each value as `value||version`:

```bash
docker exec dapr_redis redis-cli SET greeting 'good morning||2'
docker exec dapr_redis redis-cli DEL discount
```

See the [configuration guide](../../docs/building-blocks.md#configuration) for using the values in an app.
