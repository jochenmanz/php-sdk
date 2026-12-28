# Your first Dapr app

In about ten minutes you build a small shop: one request places an order, an event ships it, and a unit test covers both.
You need no knowledge of Dapr.

## What Dapr does

[Dapr](https://dapr.io/) runs a second process next to your app, the **sidecar**. Your app asks the sidecar to save a
value, publish an event or call another app, and the sidecar talks to Redis, Kafka, a cloud service or whatever you have
configured.

```
             DaprClient: save, publish, invoke, ...
  your app  ---------------------------------------->  sidecar  <---->  Redis, Kafka, other apps, ...
            <----------------------------------------
             callbacks: events, jobs, actor calls, ...
```

Five words are enough to start:

- A **building block** is one thing Dapr can do, such as state, pub/sub or workflows.
- A **component** is the backend behind a building block. It has a name, here `statestore` and `pubsub`, and a small YAML
  file says which product it is. Your code only knows the name, so Redis on your machine can be another product in production.
- The **app ID** is the name of your app, which other apps use to call it.
- A **topic** is a named channel for events. Whoever publishes to it does not know who receives them.
- A **callback** is a request from the sidecar to your app, for example to deliver an event.

## Install the tools

You need PHP 8.5 with `ext-curl` and `ext-mbstring`; Composer; Docker; and the
[Dapr CLI](https://docs.dapr.io/getting-started/install-dapr-cli/). Then run once:

```bash
dapr init
```

This starts Redis in Docker and configures two components on it: the state store `statestore` and the message broker
`pubsub`.

## Create the project

```bash
mkdir shop && cd shop
composer init --no-interaction --name=acme/shop --autoload=src/
composer config repositories.dapr-php-sdk git https://github.com/jochenmanz/php-sdk
composer require dapr/php-sdk:dev-main
mkdir -p src public tests
```

The third line is needed until version 2.0 is released. The classes in `src/` have the namespace `Acme\Shop`.

An order is a plain class. The SDK turns it into JSON and back:

```php
<?php
// src/Order.php

namespace Acme\Shop;

final readonly class Order
{
    public function __construct(
        public string $id,
        public string $item,
        public string $status = 'new',
    ) {}
}
```

This class serves a method that others can call. It saves the order and publishes an event:

```php
<?php
// src/PlaceOrder.php

namespace Acme\Shop;

use Dapr\AppCallback\InvocationEvent;
use Dapr\AppCallback\InvocationHandler;
use Dapr\Client\DaprClient;
use Dapr\State\StateItem;

final readonly class PlaceOrder implements InvocationHandler
{
    public function __construct(
        private DaprClient $dapr,
    ) {}

    public function handle(InvocationEvent $event): Order
    {
        $order = new Order(id: uniqid(), item: $event->data['item']);

        $this->dapr->state->save('statestore', new StateItem($order->id, $order));
        $this->dapr->pubsub->publish(pubsubName: 'pubsub', topicName: 'orders', data: $order);

        return $order; // sent as JSON
    }
}
```

This class receives the event. The attribute names the component and the topic:

```php
<?php
// src/ShipOrder.php

namespace Acme\Shop;

use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\TopicEvent;
use Dapr\AppCallback\TopicHandler;
use Dapr\Client\DaprClient;
use Dapr\PubSub\Subscription;
use Dapr\State\StateItem;

#[Subscription('pubsub', 'orders')]
final readonly class ShipOrder implements TopicHandler
{
    public function __construct(
        private DaprClient $dapr,
    ) {}

    public function handle(TopicEvent $event): DeliveryStatus
    {
        $order = $event->dataAs(Order::class);
        $shipped = new Order($order->id, $order->item, status: 'shipped');
        $this->dapr->state->save('statestore', new StateItem($order->id, $shipped));

        return DeliveryStatus::Success;
    }
}
```

The front controller puts both together. The handler answers every request, those of the sidecar included:

```php
<?php
// public/index.php

use Acme\Shop\PlaceOrder;
use Acme\Shop\ShipOrder;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\InvocationEvent;
use Dapr\AppCallback\SapiEmitter;
use Dapr\Client\DaprClient;
use GuzzleHttp\Psr7\ServerRequest;

require __DIR__ . '/../vendor/autoload.php';

$dapr = DaprClient::create(); // finds the sidecar by itself

$handler = new DaprAppBuilder()
    ->daprClient($dapr)
    ->invocation('orders', PlaceOrder::class, httpMethods: ['POST'])
    ->invocation('orders/{id}', static fn(InvocationEvent $call): mixed =>
        $dapr->state->get('statestore', $call->parameters['id'])->value, httpMethods: ['GET'])
    ->subscriber(ShipOrder::class)
    ->build();

new SapiEmitter()->emit($handler->handle(ServerRequest::fromGlobals()));
```

## Run it

```bash
PHP_CLI_SERVER_WORKERS=8 dapr run --app-id shop --app-port 8080 -- php -S 127.0.0.1:8080 public/index.php
```

`dapr run` starts the sidecar and your app. `--app-port` tells the sidecar where to deliver callbacks. PHP's built-in
server needs several workers, because the sidecar may call your app while your app waits for the sidecar.

In a second terminal, place an order, then read it with the ID from the answer:

```bash
curl -X POST localhost:8080/orders -H 'Content-Type: application/json' -d '{"item":"book"}'
# {"id":"676b1f0c2a9e1","item":"book","status":"new"}

curl localhost:8080/orders/676b1f0c2a9e1
# {"id":"676b1f0c2a9e1","item":"book","status":"shipped"}
```

The status is `shipped`: the event went to Redis and came back to `ShipOrder`. Another Dapr app would call the same
method by app ID, wherever it runs: `$dapr->invoke->invoke('shop', 'orders', ['item' => 'book'])`.

## Test it

`FakeSidecar` replaces the sidecar in unit tests, so they need neither Dapr nor Docker:

```bash
composer require --dev phpunit/phpunit
```

```php
<?php
// tests/OrderTest.php

use Acme\Shop\Order;
use Acme\Shop\PlaceOrder;
use Acme\Shop\ShipOrder;
use Dapr\AppCallback\InvocationEvent;
use Dapr\AppCallback\TopicEvent;
use Dapr\PubSub\CloudEvent;
use Dapr\Testing\FakeSidecar;
use PHPUnit\Framework\TestCase;

final class OrderTest extends TestCase
{
    public function testAPlacedOrderIsShipped(): void
    {
        $sidecar = new FakeSidecar();
        $dapr = $sidecar->client();

        $call = new InvocationEvent('orders', 'POST', data: ['item' => 'book'], body: '', contentType: null);
        $order = new PlaceOrder($dapr)->handle($call);
        $published = $sidecar->published('orders')[0]->data;
        self::assertSame($order->id, $published['id']);

        $event = new CloudEvent(id: '1', source: 'shop', type: 'order', data: $published);
        new ShipOrder($dapr)->handle(new TopicEvent('pubsub', 'orders', $event));
        self::assertSame('shipped', $dapr->state->get('statestore', $order->id, as: Order::class)->value->status);
    }
}
```

```bash
vendor/bin/phpunit tests
```

## If something does not work

An exception in a handler appears in the output of `dapr run`, on a line with `[dapr]`.

| Symptom | Cause |
| --- | --- |
| `ConnectionFailed` | The app was not started with `dapr run`, or `DAPR_HTTP_PORT` does not reach PHP: some servers do not pass on their environment |
| `ERR_STATE_STORE_NOT_FOUND`, `ERR_PUBSUB_NOT_FOUND` | No component has this name. The sidecar logs the components it loads |
| Events never arrive | No `--app-port`, or another component or topic name. `curl localhost:8080/dapr/subscribe` lists your subscriptions |
| An event arrives again and again | The handler throws, so the event counts as failed |
| Calls time out under load, but work one by one | Every PHP worker waits for a callback: [start more](integration.md#several-php-workers) |

## Where to go next

- **Symfony or Laravel:** [Symfony](integration.md#symfony) and [Laravel](integration.md#laravel) need three small steps, and
  then handlers are ordinary services.
- **A process with several steps** that survives crashes and waits for days: [workflows](workflows.md).
- **An object with its own state** that takes one call at a time: [actors](actors.md).
- **Everything the client can do:** [building blocks](building-blocks.md).
- **Production:** set the [tokens](integration.md#tokens), and see how to run [workers](workers.md).
