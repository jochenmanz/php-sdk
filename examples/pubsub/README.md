# Dapr Pub/Sub Example

Demonstrates publishing events with `$client->pubsub->publish()` ([publisher.php](publisher.php)) and receiving them
through `DaprAppBuilder::topic()` ([handler.php](handler.php)). The same handler runs behind a web server
([subscriber.php](subscriber.php)) or in a worker without one ([worker.php](worker.php)).

## Prerequisites

- PHP 8.5+ and Composer
- Dapr CLI and/or Docker

## Running the example

### Using Docker Compose

```bash
cd examples/pubsub
docker compose up --build
```

Compose builds from the repository root and runs both sidecars against a shared Redis broker. The publisher waits for
its sidecar before sending events; received events are written to the subscriber's error log.

Stop and remove the services:

```bash
docker compose down
```

### Using Dapr CLI

Run `composer install` from the repository root first, then run the following from `examples/pubsub`. Start Redis:

```bash
docker run --rm --name dapr-pubsub-redis -p 127.0.0.1:6379:6379 redis:7-alpine
```

Change `redisHost` in [components/pubsub.yaml](components/pubsub.yaml) to `localhost:6379` (switch back to `redis:6379`
for Docker Compose).

1. Start the subscriber in one terminal:
   ```bash
   dapr run --app-id subscriber --app-port 5002 --dapr-http-port 3501 --resources-path ./components -- php -S 127.0.0.1:5002 subscriber.php
   ```
   Or receive the events in a worker instead, which needs neither a web server nor an app port:
   ```bash
   dapr run --app-id subscriber --dapr-http-port 3501 --resources-path ./components -- php worker.php
   ```
2. Start the publisher in another terminal:
   ```bash
   dapr run --app-id publisher --dapr-http-port 3500 --resources-path ./components -- php publisher.php
   ```

See the [SDK pub/sub guide](../../docs/pubsub.md) for subscription options, delivery statuses, bulk delivery and routing
rules.
