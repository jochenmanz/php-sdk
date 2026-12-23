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

Give the built-in web server multiple workers. It defaults to one, and a request waiting on the sidecar while the
sidecar calls back into the same app deadlocks until a timeout expires. See [Web servers](#web-servers) for sizing.

`dapr run` passes `DAPR_HTTP_PORT` and, when set, `DAPR_API_TOKEN` to the child command, and the built-in server
forwards them to PHP.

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

For a lightweight local setup without external services, use `state.in-memory` and `pubsub.in-memory`:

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

`pubsub.in-memory` is unsuitable for benchmarking: `publish()` blocks while the topic's subscriber handles the previous
event.

## Web servers

Any server running PHP 8.5 or later works. Keep these Dapr-specific constraints in mind:

- **Workers.** A sidecar call can trigger a callback into the same app before returning (actor calls always do when the
  app hosts the target actor). If every worker is blocked waiting for such a call, none remains to serve the callback
  and all requests time out. Provision more workers than the number of
  requests and callbacks that can be waiting at the same time.
- **Callback limit.** The sidecar allows unlimited concurrent callbacks unless you set `--app-max-concurrency`
  (`dapr.io/app-max-concurrency` on Kubernetes). In-flight callbacks count against this limit until they return,
  including while waiting on nested calls (such as actor-to-actor calls). If waiting callbacks exhaust the limit, the
  app deadlocks regardless of free workers. Set it well above expected nested concurrency and below the worker count.
- **php-fpm.** Its default `clear_env = yes` strips environment variables from PHP. Explicitly forward the ones you use
  in the pool config: `env[DAPR_HTTP_PORT] = $DAPR_HTTP_PORT`, along with `DAPR_HTTP_ENDPOINT`, `DAPR_API_TOKEN`, and
  `APP_API_TOKEN`.
- **Long-running workers** (FrankenPHP worker mode, RoadRunner, Swoole). Build `DaprAppHandler` once per worker and
  reuse it across requests.
- **Actors in memory.** By default, actors are evicted after each turn so multiple workers can safely serve them. If a
  single long-running process serves the entire app, `new ActorConfig(..., keepActive: true)`
  (`actors_config.keep_active: true` in Symfony and Laravel) avoids reloading state. Never enable it with multiple
  workers, or they will overwrite each other's changes.
- **Read-only file systems.** Actor proxies are generated PHP files. Without a writable cache or temporary directory,
  generate them at build time: list the interfaces
  under `actor_proxies`, then run `cache:warmup` (Symfony) or `php artisan dapr:proxies` (Laravel).

## Workers

A [workflow worker](workflows.md#running-a-worker), [topic worker](pubsub.md#receiving-events-without-a-web-server),
[actor worker](actors.md#hosting-actors-without-a-web-server) or
[configuration worker](building-blocks.md#configuration) is a dedicated long-running process. It connects to the
sidecar's gRPC port and listens on no port of its own. Run it under a process manager that restarts it on failure, and restart it
on every deployment. Only a workflow worker that dispatches to the web server can keep running. Install `ext-pcntl` for
graceful shutdown on `SIGTERM` or `SIGINT`. The worker stops taking work at its next scheduler check and drains in-flight
activities, events or actor turns.
Allow at least the duration of the longest one for shutdown. Without the extension, use `stop()` for a programmatic drain.
A signal stops every worker of the process, including one that starts within half a second after it.

With `dispatchingTo()`, the worker is lightweight enough to run beside the web server, for example as a second container in
the same pod, where it reaches both the Dapr sidecar and the app over localhost. Install `ext-curl` in the worker to
dispatch multiple requests concurrently. The fallback HTTP transport blocks the process until the request finishes.

One sidecar is enough for an app unless it combines an actor worker with HTTP callbacks:

| The app runs | Sidecars |
| --- | --- |
| A web server that Dapr calls, with or without workflow and configuration workers | One, with `--app-port` |
| Workers only, of any kind | One, without `--app-port` |
| Topic and actor workers that dispatch to the web server | One, without `--app-port` |
| An actor worker, and a web server that receives jobs, bindings, invocations or events from Dapr | Two: one with `--app-port` for the web server and one without for the worker |

Dapr rejects actor streams on a sidecar that calls the app over HTTP. A topic worker does run beside such a sidecar, but the
two then compete for the same events. Two sidecars of one app need different app IDs: the actor worker's sidecar is an app of
its own, which other apps still reach by actor type. State is stored per app ID by default, so the two do not see each other's
keys.

The web server must then not register the actor types of the worker. Otherwise Dapr places an actor on either sidecar, and
after a move it seems to have lost its state. In plain PHP, build a handler without `actors()` for the web server. In Symfony
and Laravel, let an environment variable decide whether the `actors` configuration is filled, and set it only for
`dapr:actors`.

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

  Without `APP_API_TOKEN` set, `DaprAppHandler` accepts requests from any caller. When set, any callback missing the
  matching `dapr-api-token` header receives `401`. `GET /healthz` is exempt because Dapr and Kubernetes health probes
  send no token.
- **Health.** `/healthz` returns `200` while PHP is responsive. Pass a custom `Dapr\Actors\HealthCheck` to
  `DaprAppBuilder::healthCheck()` if the app is ready only once its own dependencies are.
- **Startup.** The app may start before its sidecar. A worker or job that calls Dapr immediately should wait with
  `$client->sidecar->awaitSidecarStarted()`.
- **Kubernetes Jobs.** A pod does not terminate while its sidecar is running. Shut down the sidecar when the job finishes;
  see [Waiting for and stopping the sidecar](client.md#waiting-for-and-stopping-the-sidecar).

## Failures

Two layers handle them, and they do not overlap:

- Between your app and the sidecar: the client's `timeout` and `retries` options, see
  [Creating a Dapr Client](client.md#creating-a-dapr-client).
- Between the sidecar and other apps, brokers and stores: a Dapr
  [resiliency policy](https://docs.dapr.io/operations/resiliency/). Prefer it to retry loops in PHP.

Set a call `timeout` shorter than the request timeout of your web server. The default is 60 seconds.
