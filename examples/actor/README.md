# Actor

A counter with its own state. [Counter.php](Counter.php) is the actor, and [client.php](client.php) calls it through its
interface.

Start the app that hosts the actor:

```bash
PHP_CLI_SERVER_WORKERS=8 dapr run --app-id counter --app-port 8080 --dapr-http-port 3500 -- php -S 127.0.0.1:8080 examples/actor/index.php
```

In another terminal, run this several times. Each customer has a counter of their own, which continues where it was, also after a
restart of the app:

```bash
DAPR_HTTP_PORT=3500 php examples/actor/client.php customer-7
```

## Without a web server

[worker.php](worker.php) hosts the same actor in a long-running process. Its sidecar must not have an `--app-port`:

```bash
dapr run --app-id counter --dapr-http-port 3500 -- php examples/actor/worker.php
```

See the [guide to actors](../../docs/actors.md).
