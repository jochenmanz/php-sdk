# Dapr Pub/Sub Example

This example demonstrates how to use the Dapr PHP SDK for publish/subscribe messaging.

## Features Demonstrated

- Publishing events to a topic
- Subscribing to topics
- Handling incoming events

## Prerequisites

- PHP 8.5+
- Dapr CLI
- Docker

## Running the Example

### Using Dapr CLI

Run `composer install` from the repository root first. The examples share the
repository's autoloader. Run the following commands from `examples/pubsub`.
Start Redis (used by both sidecars):

```bash
docker run --rm --name dapr-pubsub-redis -p 127.0.0.1:6379:6379 redis:7-alpine
```

For the CLI workflow, change `redisHost` in `components/pubsub.yaml` to
`localhost:6379`. Use `redis:6379` again for Docker Compose.

1. Start the subscriber in one terminal:
   ```bash
   dapr run --app-id subscriber --app-port 5002 --dapr-http-port 3501 --resources-path ./components -- php -S 127.0.0.1:5002 subscriber.php
   ```

2. Start the publisher in another terminal:
   ```bash
   dapr run --app-id publisher --dapr-http-port 3500 --resources-path ./components -- php publisher.php
   ```

### Using Docker Compose

1. Start the services:
   ```bash
   docker compose up --build
   ```

Compose builds from the repository root and runs explicit entrypoints. Each
sidecar shares its application's network namespace, and both use the same Redis
broker. The publisher waits for its sidecar before sending events. Received
events are written to the subscriber's error log, not its HTTP response.

2. Stop and remove the services:
   ```bash
   docker compose down
   ```

## API Reference

The pub/sub API supports the following operations:

| Operation | Method | Endpoint |
|-----------|--------|----------|
| Publish | POST | `/v1.0/publish/{pubsubname}/{topic}` |

## Subscription Configuration

Subscriptions can be configured via:

1. **Code**: Using the `Subscription` class in your application
2. **Components**: Using Kubernetes-style YAML files in the components directory

### Example Subscription

```php
use Dapr\PubSub\Subscription;

$subscription = new Subscription(
    pubsubname: 'orderpubsub',
    topic: 'orders',
    route: '/orders'
);
```

## Message Format

Messages are published as JSON with the following structure:

```json
{
    "orderId": 1,
    "product": "Product 1",
    "quantity": 10,
    "timestamp": "2024-01-15T10:30:00+00:00"
}
```
