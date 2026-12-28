# Workers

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
second kind needs little memory and can run next to the web server.

A worker finds its sidecar through `DAPR_GRPC_PORT` and `DAPR_HTTP_PORT`, see [the client](client.md#creating-a-dapr-client). Next to a web
server, both processes need the ports of the same sidecar. `dapr run` chooses them at random unless you set `--dapr-grpc-port` and
`--dapr-http-port`.

## How many sidecars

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
