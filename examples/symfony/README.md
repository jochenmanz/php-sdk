# Symfony Example

A Symfony 8 app that loads the SDK's `DaprBundle`, serves the sidecar's callbacks and includes a controller for sample client calls.

- [Kernel.php](src/Kernel.php) registers the bundle and imports the Dapr routes with `$routes->import('.', 'dapr')`,
  which serve the sidecar's actor, health, subscription, binding and job callbacks.
- [config/packages/dapr.php](config/packages/dapr.php) registers `DemoActor`, actor reentrancy and an `orders` subscription.
- [DaprDemoController](src/Controller/DaprDemoController.php) injects `DaprClient` and calls state, actors, pub/sub,
  service invocation, secrets, bindings, configuration, locks, metadata and workflows under `/dapr/demo/...`.

The [components](components) provide disposable in-memory state and pub/sub. The demo is reachable on loopback
with Symfony debug disabled. Use sample data, since state disappears when the sidecar restarts and the demo routes
allow callers on the local machine to change it.

## Running the example

Requirements: Docker with Docker Compose.

The image is built from the repository root and installs the SDK from this checkout. Start it from this directory:

```bash
docker compose up --build -d
```

The container starts several PHP HTTP workers so one request can wait on Dapr while another worker handles the
actor callback.

Then call the demo routes, for example:

```bash
curl -s localhost:8080/dapr/demo/state/save/greeting/hello
curl -s localhost:8080/dapr/demo/state/get/greeting
curl -s localhost:8080/dapr/demo/actor/increment/demo-1
curl -s localhost:8080/dapr/demo/pubsub/publish/orders
curl -s localhost:8080/dapr/demo/metadata
```

`/dapr/demo/all` checks health, writes and deletes sample state, and reads sidecar metadata. The configuration,
lock, secret, and binding routes require their corresponding components, and workflow execution requires a worker.
The secret endpoints report only presence or count.

Stop and remove the containers:

```bash
docker compose down
```
