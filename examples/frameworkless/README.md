# Plain PHP

[index.php](index.php) receives every kind of callback without a framework: events, bulk events, an input binding, a job and
actor calls. Requests that are not from Dapr go to a handler of the app.

```bash
PHP_CLI_SERVER_WORKERS=8 dapr run --app-id frameworkless --app-port 8080 --dapr-http-port 3500 -- \
  php -S 127.0.0.1:8080 examples/frameworkless/index.php
```

In another terminal, let Dapr call the app:

```bash
dapr publish --publish-app-id frameworkless --pubsub pubsub --topic orders --data '{"id": 1}'
curl -X POST localhost:3500/v1.0/jobs/nightly-report -d '{"dueTime": "1s", "data": {"format": "pdf"}}'
curl -X POST localhost:3500/v1.0/actors/Counter/a/method/increment
curl localhost:8080/ # a route of the app itself
```

The first terminal prints the event and the job. See [Hosting the app callbacks](../../docs/hosting.md).
