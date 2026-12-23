# Running and deploying

A Dapr app is your PHP web server with a sidecar next to it. The sidecar calls your app on its port, your app calls the
sidecar on `DAPR_HTTP_PORT` (default 3500). [Hosting the app callbacks](hosting.md) covers the PHP side of the callbacks.

## Local development

```bash
dapr init   # once: installs Dapr with a Redis state store `statestore` and message broker `pubsub`

PHP_CLI_SERVER_WORKERS=16 dapr run --app-id orders --app-port 8080 -- php -S 127.0.0.1:8080 public/index.php
```

| App | Command after `--` |
| --- | --- |
| Plain PHP | `php -S 127.0.0.1:8080 public/index.php` |
| Symfony | `php -S 127.0.0.1:8080 -t public public/index.php` |
| Laravel | `php artisan serve --port=8080 --no-reload` |

Give the built-in web server many workers. It has one by default, and a request that waits for the sidecar while the
sidecar calls the same app blocks both until a timeout ends the wait. [Web servers](#web-servers) says how many you need.

`dapr run` passes `DAPR_HTTP_PORT` and, when it is set, `DAPR_API_TOKEN` to the command it starts. The built-in server
hands them on to PHP.

To start several apps at once, describe them in `dapr.yaml` and run `dapr run -f .`:

```yaml
version: 1
common:
  resourcesPath: ./components
apps:
  - appID: orders
    appDirPath: ./orders
    appPort: 8080
    command: ["php", "-S", "127.0.0.1:8080", "public/index.php"]
    env:
      PHP_CLI_SERVER_WORKERS: "16"
  - appID: billing
    appDirPath: ./billing
    appPort: 8081
    command: ["php", "-S", "127.0.0.1:8081", "public/index.php"]
    env:
      PHP_CLI_SERVER_WORKERS: "16"
```

Components without any server, for a first try or a test, are `state.in-memory` and `pubsub.in-memory`:

```yaml
# components/dapr.yaml
apiVersion: dapr.io/v1alpha1
kind: Component
metadata:
  name: statestore
spec:
  type: state.in-memory
  version: v1
  metadata:
    - name: actorStateStore
      value: "true"         # lets actors use this store
---
apiVersion: dapr.io/v1alpha1
kind: Component
metadata:
  name: pubsub
spec:
  type: pubsub.in-memory
  version: v1
  metadata: []
```

`pubsub.in-memory` is no measure of performance: a publish waits while the topic's subscriber still handles the previous
event.

## Web servers

Any server that runs PHP 8.5 works. What matters for Dapr:

- **Workers.** A call to the sidecar can lead to a callback into the same app before it returns: an actor call always
  does when the app hosts the actor. When every worker waits for such a call, no worker is left to answer it, and all of
  them time out. Have more workers than requests and callbacks that wait like this at the same time.
- **Callback limit.** The sidecar makes any number of callbacks at once unless you set `--app-max-concurrency`
  (`dapr.io/app-max-concurrency` on Kubernetes). The limit counts a callback until it returns, also while it waits for
  another one, such as an actor that calls an actor. If waiting callbacks use it up, the app stalls however many workers
  are free. Set it well above the number of callbacks that can wait at once, and below the number of workers.
- **php-fpm.** Its `clear_env = yes` default hides environment variables from PHP. Pass on the ones you use in the
  pool file: `env[DAPR_HTTP_PORT] = $DAPR_HTTP_PORT`, and the same for `DAPR_HTTP_ENDPOINT`, `DAPR_API_TOKEN` and
  `APP_API_TOKEN`.
- **Long-running workers** (FrankenPHP worker mode, RoadRunner, Swoole). Build the `DaprAppHandler` once per worker and
  reuse it for every request.
- **Actors in memory.** By default an actor leaves memory after each call, so any number of workers can serve it. If one
  long-running process serves the whole app, `new ActorConfig(..., keepActive: true)` (`actors_config.keep_active: true`
  in Symfony and Laravel) saves reading its state again. Never set it with several: they would overwrite each other's
  changes.
- **Read-only file systems.** Actor proxies are generated PHP files. Without a writable cache or temporary directory,
  generate them at build time: list the interfaces
  under `actor_proxies`, then run `cache:warmup` (Symfony) or `php artisan dapr:proxies` (Laravel).

## Workflow workers

A [workflow worker](workflows.md#running-a-worker) is a process of its own that keeps running. It needs the sidecar's gRPC
port and no port of its own. Let a process manager restart it, and restart it with every deployment unless it dispatches
to the web server. On `SIGTERM` it finishes the work in progress, so give it as much time to stop as your longest activity
takes.

With `dispatchingTo()` it is small enough to run beside the web server, for example as a second container in the same pod,
where it reaches both the sidecar and the app on localhost.

## Kubernetes

Annotate the pod, and the Dapr operator adds the sidecar:

```yaml
metadata:
  annotations:
    dapr.io/enabled: "true"
    dapr.io/app-id: "orders"
    dapr.io/app-port: "8080"
    dapr.io/enable-app-health-check: "true"      # stops deliveries while the app does not answer
    dapr.io/app-health-check-path: "/healthz"    # served by DaprAppHandler
    dapr.io/api-token-secret: "dapr-api-token"
    dapr.io/app-token-secret: "app-api-token"
```

- **Tokens.** Both annotations name a Kubernetes secret whose key is `token`, and they configure the sidecar only. Give
  your own container the same values:

  ```yaml
  env:
    - name: DAPR_API_TOKEN            # your app proves itself to the sidecar
      valueFrom: { secretKeyRef: { name: dapr-api-token, key: token } }
    - name: APP_API_TOKEN             # the sidecar proves itself to your app
      valueFrom: { secretKeyRef: { name: app-api-token, key: token } }
  ```

  Without `APP_API_TOKEN` in the app, `DaprAppHandler` answers every caller. With it, a callback without the matching
  `dapr-api-token` header gets a `401`. The exception is `GET /healthz`, because Dapr's and Kubernetes' probes send no
  token.
- **Health.** `/healthz` answers `200` while PHP does. Pass your own `Dapr\Actors\HealthCheck` to
  `DaprAppBuilder::healthCheck()` when the app is only ready once its own dependencies are.
- **Startup.** The app may start before its sidecar. A worker or job that calls Dapr immediately should first wait with
  `$client->sidecar->awaitSidecarStarted()`.
- **Kubernetes Jobs.** A pod does not complete while its sidecar runs. End it with the job, see
  [Waiting for and stopping the sidecar](client.md#waiting-for-and-stopping-the-sidecar).

## Failures

Two layers handle them, and they do not overlap:

- Between your app and the sidecar: the client's `timeout` and `retries` options, see
  [Creating a Dapr Client](client.md#creating-a-dapr-client).
- Between the sidecar and other apps, brokers and stores: a Dapr
  [resiliency policy](https://docs.dapr.io/operations/resiliency/). Prefer it to retry loops in PHP.

Set a call `timeout` shorter than the request timeout of your web server. The default is 60 seconds.
