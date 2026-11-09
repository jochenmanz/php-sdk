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

1. Start the subscriber in one terminal:
   ```bash
   dapr run --app-id subscriber --app-port 5002 --dapr-http-port 3501 -- php subscriber.php
   ```

2. Start the publisher in another terminal:
   ```bash
   dapr run --app-id publisher --dapr-http-port 3500 -- php publisher.php
   ```

### Using Docker Compose

1. Start the services:
   ```bash
   docker-compose up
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
