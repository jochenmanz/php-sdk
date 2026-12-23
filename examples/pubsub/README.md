# Pub/sub

[publisher.php](publisher.php) publishes five orders, and [handler.php](handler.php) receives them.

Start the subscriber:

```bash
dapr run --app-id subscriber --app-port 5002 -- php -S 127.0.0.1:5002 examples/pubsub/subscriber.php
```

In another terminal, start the publisher. The first terminal then prints the orders:

```bash
dapr run --app-id publisher -- php examples/pubsub/publisher.php
```

## Without a web server

[worker.php](worker.php) receives the events with the same handler in a long-running process. Start it instead of the first
command, without an `--app-port`:

```bash
dapr run --app-id subscriber -- php examples/pubsub/worker.php
```

See the [guide to pub/sub](../../docs/pubsub.md).
