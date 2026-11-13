# Symfony Example

A Symfony 8 app that loads the SDK's `DaprBundle` and exposes every building block through one demo controller.

- [Kernel.php](src/Kernel.php) registers the bundle and imports the Dapr routes with `$routes->import('.', 'dapr')`,
  which serve the sidecar's actor, health, subscription, binding and job callbacks.
- [config/packages/dapr.php](config/packages/dapr.php) configures the bundle: the sidecar port, the `DemoActor`, actor
  reentrancy and an `orders` subscription.
- [DaprDemoController](src/Controller/DaprDemoController.php) injects `DaprClient` and calls state, actors, pub/sub,
  service invocation, secrets, bindings, configuration, locks, metadata and workflows under `/dapr/demo/...`.

The components in [components/](components) are in-memory, so no external services are needed.

## Running the example

Requirements: Docker with Docker Compose.

The image is built from the repository root and installs the SDK from this checkout. From this directory:

```bash
docker compose up --build -d
```

Then call the demo routes, for example:

```bash
curl -s localhost:8080/dapr/demo/state/save/greeting/hello
curl -s localhost:8080/dapr/demo/state/get/greeting
curl -s localhost:8080/dapr/demo/actor/increment/demo-1
curl -s localhost:8080/dapr/demo/pubsub/publish/orders
curl -s localhost:8080/dapr/demo/metadata
```

`/dapr/demo/all` runs a short tour of the building blocks. Secrets, bindings and workflows need components or a
workflow worker that this example does not configure, so those routes report an error from the sidecar.

Stop and remove the containers:

```bash
docker compose down
```
