# Running and deploying

A Dapr app is your PHP process with a sidecar next to it. This guide shows how to start both on your machine, what to watch for
on a server, and how to run them on Kubernetes.

## Local development

`dapr run` starts the sidecar and your app, and tells the app where to find the sidecar:

```bash
PHP_CLI_SERVER_WORKERS=16 dapr run --app-id orders --app-port 8080 -- php -S 127.0.0.1:8080 public/index.php
```

| App | Command after `--` |
| --- | --- |
| Plain PHP | `php -S 127.0.0.1:8080 public/index.php` |
| Symfony | `php -S 127.0.0.1:8080 -t public public/index.php` |
| Laravel | `php artisan serve --port=8080 --no-reload` |

The built-in server has one worker by default. That is not enough, see [Web servers](#web-servers). Without `--app-port` the
sidecar cannot call your app, which is right for a [worker](#workers) or a script.

Dapr reads the components from `~/.dapr/components`, where `dapr init` has put `statestore` and `pubsub` on Redis. Use
`--resources-path ./components` for the components of your project.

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

Components that need no other service are practical for tests and first steps:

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

With `pubsub.in-memory`, `publish()` waits while the subscriber still handles the previous event, so do not measure speed with it.

## Web servers

Any server running PHP 8.5 or later works. Keep these Dapr-specific constraints in mind:

- **Enough workers.** While your app waits for the sidecar, the sidecar may call your app, for example when you call an actor
  that the same app hosts. If every PHP worker waits like this, none is left to answer, and all requests time out. So have more
  workers than requests and callbacks that can wait at the same time.
- **No low limit for callbacks.** `--app-max-concurrency` (`dapr.io/app-max-concurrency` on Kubernetes) limits how many
  callbacks the sidecar sends at once. Callbacks that wait for others count too, so a low limit can block the app for good. It is
  unlimited by default. If you set it, stay well above the number of nested calls and below the number of workers.
- **php-fpm.** Its default `clear_env = yes` strips environment variables from PHP. Explicitly forward the ones you use
  in the pool config: `env[DAPR_HTTP_PORT] = $DAPR_HTTP_PORT`, along with `DAPR_GRPC_PORT`, `DAPR_HTTP_ENDPOINT`,
  `DAPR_GRPC_ENDPOINT`, `DAPR_API_TOKEN`, and `APP_API_TOKEN`.
- **Long-running workers** (FrankenPHP worker mode, RoadRunner, Swoole). Build `DaprAppHandler` once per worker and
  reuse it across requests. For Swoole, follow [this example](hosting.md#in-a-swoole-server).
- **Read-only file systems.** Create the [proxy classes of actors](actors.md#generated-proxy-classes) during the build. An app that
  hosts actors also needs a writable [folder for temporary files](actors.md#busy-actors).

## Workers

A worker is a long-running PHP process that opens a stream to the sidecar's gRPC port and receives its work there. It listens on
no port of its own and needs no gRPC extension.

| Worker | Receives | Command in Symfony and Laravel |
| --- | --- | --- |
| [`WorkflowWorker`](workflows.md#running-a-worker) | the steps of workflows, their only way to run | `dapr:workflows` |
| [`TopicWorker`](pubsub.md#receiving-events-without-a-web-server) | events | `dapr:topics` |
| [`ActorWorker`](actors.md#hosting-actors-without-a-web-server) | actor calls | `dapr:actors` |
| [`ConfigurationWorker`](building-blocks.md#configuration) | changes of the configuration | |

- **Extensions:** install `ext-pcntl`, so that a worker finishes its current work on `SIGTERM` or `SIGINT`. Without it, only `stop()` ends it cleanly.
- **Restarts:** a worker reconnects by itself. After five failures in a row `run()` throws, so let systemd, Supervisor or
  Kubernetes start it again. Restart it with every deployment, unless it is a workflow worker that dispatches to the web server.
- **Limits:** PHP code that runs for days tends to collect memory. Let a worker end by itself, and its supervisor start a fresh one:
  `dapr:topics --time-limit=3600 --memory-limit=128M` in Symfony, `dapr:topics --max-time=3600 --memory=128` in Laravel, and the same
  for the other two. It finishes its work first, while PHP's own `memory_limit` would end it in the middle. It exits without an
  error, so the supervisor has to restart it in that case too (`Restart=always` in systemd). In plain PHP, call `stop()`.
- **Time to stop:** give it at least as long as its longest activity, event or actor call takes.
- **A second PHP process:** a worker that does the work itself starts a small one, `relay-to-sidecar.php`. It holds the connection and
  answers the sidecar, which checks every ten seconds whether the worker is alive, also while your code blocks. It ends with the
  worker. Otherwise Dapr would close the connection and deliver the same work again, over and over. So do not switch off
  `proc_open()`. Without it, and on Windows, work must not block for more than about ten seconds; the worker logs a warning when it starts.
  If your code starts child processes, wait for each by its ID: `pcntl_wait()` would also wait for this one.
- **Fresh services:** after each event, actor call and workflow step, the commands of Symfony reset the services of your app, such as
  Doctrine's entity manager, and those of Laravel forget its `scoped()` bindings, as the queue workers of both do. In plain PHP, clean up in your handler.
- **Shared services:** work that runs at the same time shares these services, for example with several topics or `--concurrency`. The
  reset waits until none is running. If that takes more than ten seconds, the topic and workflow workers hold new work back for up to two
  seconds each time. An actor worker cannot do this, because a running actor may wait for the next call. So where work takes longer than
  that and always overlaps, or in a busy actor worker, the reset may not come at all. If your handlers change shared services, run a
  worker with one topic and without `--concurrency`, or pass the work on with `--dispatch`: the web server then gives each request
  services of its own.

A worker does the work itself (`inProcess()`) or passes it to your web server (`dispatchingTo()`, or `--dispatch=URL`). The
second kind needs little memory and can run next to the web server, for example as a second container in the same pod.

On your machine, start the web server with its sidecar on fixed ports, and the worker in a second terminal:

```bash
PHP_CLI_SERVER_WORKERS=16 dapr run --app-id shop --app-port 8080 --dapr-http-port 3500 --dapr-grpc-port 50001 -- \
    php -S 127.0.0.1:8080 public/index.php

DAPR_HTTP_PORT=3500 DAPR_GRPC_PORT=50001 php worker.php # or php bin/console dapr:workflows, php artisan dapr:workflows
```

### How many sidecars

One sidecar is enough for an app unless it combines an actor worker with HTTP callbacks:

| The app runs | Sidecars |
| --- | --- |
| A web server that Dapr calls, with or without workflow and configuration workers | One, with `--app-port` |
| Workers only, of any kind | One, without `--app-port` |
| Topic and actor workers that dispatch to the web server | One, without `--app-port` |
| An actor worker, and a web server that receives jobs, bindings, invocations or events from Dapr | Two: one with `--app-port` for the web server and one without for the worker |

Dapr refuses actor streams on a sidecar that calls the app over HTTP. A topic worker does run next to such a sidecar, but the
two then compete for the same events.

Two sidecars need two app IDs. The one of the actor worker is then an app of its own. Others still reach its actors by type,
but by default Dapr stores state per app ID, so the two do not see each other's keys.

The web server must not register the actor types of the worker. Otherwise Dapr places an actor on either sidecar, and after a
move it seems to have lost its state. In plain PHP, build a handler without `actors()` for the web server. In Symfony, give the worker an environment of its own: move
`actors` below `when@actors:` in `dapr.yaml`, and start the worker with `APP_ENV=actors`. In Laravel, let a variable decide:
`'actors' => env('HOST_ACTORS') ? [['class' => App\Actors\Counter::class]] : []`.

## Kubernetes

Install Dapr in the cluster with `dapr init -k`, and apply your component files with `kubectl apply -f components/`
([Dapr's guide](https://docs.dapr.io/operations/hosting/kubernetes/)). Then annotate the pods of your app, and Dapr adds the
sidecar:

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

- **Health.** `/healthz` returns `200` while PHP is responsive. Pass a custom `Dapr\Actors\HealthCheck` to
  `DaprAppBuilder::healthCheck()` if the app is ready only once its own dependencies are.
- **Startup.** The app may start before its sidecar. A worker or job that calls Dapr immediately should wait with
  `$client->sidecar->awaitStarted()`.
- **Kubernetes Jobs.** A pod does not terminate while its sidecar is running. Shut down the sidecar when the job finishes;
  see [Waiting for and stopping the sidecar](client.md#waiting-for-and-stopping-the-sidecar).

## Tokens

Two tokens protect the way between the app and its sidecar. Set both in production.

| Variable | Protects | Set it for |
| --- | --- | --- |
| `APP_API_TOKEN` | your app: a callback without this token gets a `401`. Without the variable, **anybody who reaches the port can call your handlers**. | the app and the sidecar |
| `DAPR_API_TOKEN` | the sidecar: it only accepts calls with this token, which the client sends for you. | the app and the sidecar |

On Kubernetes, the two annotations above name secrets with the key `token`, and give them to the sidecar only. Give your own
container the same values:

```yaml
env:
  - name: DAPR_API_TOKEN
    valueFrom: { secretKeyRef: { name: dapr-api-token, key: token } }
  - name: APP_API_TOKEN
    valueFrom: { secretKeyRef: { name: app-api-token, key: token } }
```

Only `GET /healthz` works without a token, because health probes send none.

If a callback arrives with a token but the app has none, the SDK logs an error. Often php-fpm
[removes the variable](#web-servers).

The sidecar adds the app token to everything that it passes on, also to calls from other apps through service invocation. If not
every app in the namespace may call yours, restrict them with
[Dapr's access control](https://docs.dapr.io/operations/configuration/invoke-allowlist/).

### Routes of your own

The SDK checks the token for the callbacks that it serves, and for the fallback of the app handler. If Dapr calls an ordinary route
of your Symfony or Laravel app, for example for a subscription without a handler, check it there:

```php
use Symfony\Component\HttpFoundation\Request; // Laravel's request extends it

final readonly class AppTokenCheck
{
    public function __construct(
        #[\SensitiveParameter]
        private string $token,
    ) {
        if ($token === '') {
            throw new \LogicException('APP_API_TOKEN is not set.');
        }
    }

    public function accepts(Request $request): bool
    {
        return hash_equals($this->token, (string) $request->headers->get('dapr-api-token'));
    }
}
```

In Symfony, pass it `'%env(APP_API_TOKEN)%'`, and in Laravel `getenv('APP_API_TOKEN') ?: config('dapr.environment.APP_API_TOKEN', '')`.
Answer with a `401` if it returns `false`. A [handler](hosting.md#handlers) needs none of this.

## Failures

- Between your app and the sidecar, the client's [`timeout` and `retries`](client.md#timeouts-retries-and-logging) apply. Keep the
  timeout shorter than the request timeout of your web server. The default is 60 seconds.
- Between the sidecar and other apps, brokers and stores, a Dapr
  [resiliency policy](https://docs.dapr.io/operations/resiliency/) applies. Prefer it to loops in PHP.
- With Redis as the broker, set a [retry policy, a dead-letter topic or both](pubsub.md#dead-letters-and-retries). Without them, one
  exception in a handler loses the event.
