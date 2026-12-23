# Benchmarks

Each script prints the median of several rounds. Look at the CPU time first: other programs on the same machine disturb it less
than the elapsed time. Pass the root of another checkout to compare two versions.

| Script | What it measures |
| --- | --- |
| `client.php [root]` | Calls to a local HTTP server, one after the other and in `Concurrent::all()`, beside the same request with plain cURL |
| `cold.php [root]` | What PHP-FPM does for each request: load the SDK from the opcache, then create a client, make a call or handle an event |
| `worker.php [root]` | Events that a `TopicWorker` receives over gRPC, hands to the app and confirms |
| `workflow-replay.php [root]` | The replay of a workflow with up to 1,600 finished activities |

Switch the opcache on, as in production, and coverage off:

```bash
php -d opcache.enable_cli=1 -d pcov.enabled=0 scripts/benchmark/client.php
```

`server.php` is the HTTP server that the scripts start. For numbers that mean something, install without dev packages
(`composer install --no-dev`) before you run `cold.php`.
