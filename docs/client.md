# The Dapr client

`Dapr\Client\DaprClient` makes every call from your app to the sidecar. It has one property per building block: `state`,
`pubsub`, `invoke`, `actor`, `workflow`, `jobs`, `secret`, `binding`, `configuration`, `lock`, `crypto`, `conversation`,
`binaryStore`, `search`, `vector`, `metadata` and `sidecar`. [Building blocks](building-blocks.md) shows what each can do.
This guide covers what they share: settings, types, errors and concurrency.

## Creating a Dapr client

```php
$client = \Dapr\Client\DaprClient::create();

$client->state->save('statestore', new \Dapr\State\StateItem('greeting', 'hello'));
$client->pubsub->publish(pubsubName: 'pubsub', topicName: 'orders', data: ['id' => 1]);
```

In Symfony and Laravel, inject `DaprClient` instead. The settings below are under `dapr.client` in the configuration
([Symfony](hosting.md#symfony), [Laravel](hosting.md#laravel)).

`create()` finds the sidecar through environment variables, which `dapr run` and Kubernetes set for you. It reads the
process environment, then `$_SERVER` and `$_ENV`, so a `.env` file works too.

| Variable | Meaning |
| --- | --- |
| `DAPR_HTTP_PORT` | Port of the sidecar on localhost, 3500 by default |
| `DAPR_HTTP_ENDPOINT` | Address of a sidecar elsewhere, such as `https://dapr.example.com`; wins over the port |
| `DAPR_GRPC_PORT`, `DAPR_GRPC_ENDPOINT` | The same for gRPC, 50001 by default. Used by [workers](deployment.md#workers) and the few operations that Dapr offers only over gRPC |
| `DAPR_API_TOKEN` | Token that the sidecar expects from your app |

## Timeouts, retries and logging

```php
$client = \Dapr\Client\DaprClient::create(timeout: 10.0, retries: 3, logger: $logger);
```

| Argument | Default | Meaning |
| --- | --- | --- |
| `timeout` | 60 s | Limit for a whole call; `null` for none. A [streamed](concurrency.md#what-still-blocks) call may take longer, but fails after this time without progress |
| `connectTimeout` | 5 s | Limit for the connection |
| `retries` | 0 | How often to repeat a failed call that is safe to repeat |
| `logger` | none | A PSR-3 logger. One debug line per call with method, path, status and duration |

`retries` repeats a call that got no response or a `503`, with increasing pauses. It applies to calls that are safe to repeat,
such as `state->get()` and `state->delete()`. It never repeats a `POST`, such as `state->save()`, `publish()` or `lock()`, nor
an `invoke`, an actor call or an output binding, because the first attempt may have worked. A delete with an ETag is repeated only after a `503`, for the same reason. Neither
retries nor logging apply to operations over gRPC. With libcurl before 7.80, as on RHEL 9, each call that is not safe to repeat
opens a connection of its own, because cURL itself could otherwise send it twice.

These settings cover the way to the sidecar. How the sidecar repeats its own calls to other apps, brokers and stores is
configured in Dapr, with a [resiliency policy](https://docs.dapr.io/operations/resiliency/).

Calls go over HTTP with PHP's cURL extension. They respect the variables `http_proxy` (in lowercase only),
`https_proxy`, `all_proxy` and `no_proxy`, and check TLS certificates as every PHP cURL call does (`curl.cainfo` in `php.ini`). The client never follows a redirect, which could
take the API token elsewhere.

To talk to another sidecar than the one in the environment, pass a transport:

```php
$client = \Dapr\Client\DaprClient::create(transport: new \Dapr\Client\Transport\CurlTransport(
    new \Dapr\Client\SidecarConfig('http://localhost:3501'),
    timeout: 10.0,
));
```

`transport` takes any `Dapr\Client\Transport\SidecarTransport`, so you can also wrap or replace it. Calls of a transport that is
no `PollableTransport` [block a concurrent group](concurrency.md#what-still-blocks).

### Tracing with OpenTelemetry

Outgoing calls are plain cURL calls, so the official package
[`open-telemetry/opentelemetry-auto-curl`](https://github.com/opentelemetry-php/contrib-auto-curl) can create a span for each and
pass the `traceparent` header to the sidecar. It needs the PHP extension `opentelemetry` and no change to your code. It does not
cover what workers receive over gRPC.

## Typed values

Values you send are encoded as JSON. Values you read are decoded JSON unless you name a type with `as`. The SDK then builds
that type, here from its constructor parameters:

```php
final readonly class Order
{
    public function __construct(
        public string $id,
        public Money $total,                    // nested classes are built the same way
        public OrderStatus $status,             // a backed enum, from its value
        public \DateTimeImmutable $placedAt,    // from an ISO-8601 string
        public array $lines = [],               // decoded JSON, left as it is
    ) {}
}

$client->state->save('statestore', new \Dapr\State\StateItem('order-1', $order)); // public properties, as JSON
$order = $client->state->get('statestore', 'order-1', as: Order::class)->value;
$total = $client->invoke->invoke('billing', 'total', ['id' => 'order-1'], as: Money::class);
```

`as` takes a class name, `array`, `string`, `int`, `float`, `bool`, or `mixed` for whatever was sent, which is the default. A missing key
and an empty response give `null` whatever the type. Any other value that does not fit throws an `\InvalidArgumentException`.

Editors and static analysis (PHPStan, Psalm, Mago) know the type: `$order` above is `Order|null`, so handle the `null`:

```php
$order = $client->state->get('statestore', 'order-1', as: Order::class)->value
    ?? throw new \RuntimeException('There is no such order.');
```

The same rules fill the properties of a state object and the result of an actor method, from its declared return type. In a
[callback handler](hosting.md#handlers), `dataAs()` takes only classes, and throws a `MalformedPayload` when the payload is empty or
does not fit.

- **Classes** are filled through their constructor parameters and remaining public properties. A class with a static
  `fromArray()` method builds itself. Implement `JsonSerializable` to change what is sent.
- **Lists of objects:** a property declared `array` keeps the decoded JSON. Convert its elements yourself.
- **Scalars** follow PHP's rules: `"2"` fills an `int` with `2`. A fractional value for an `int` is rejected. Check values in the
  constructor or in `fromArray()`, and throw an `\InvalidArgumentException`.
- **Dates** are sent as ISO 8601 with microseconds, and a `DateInterval` as an ISO 8601 duration. `DateTimeInterface` is read
  as `DateTimeImmutable`.
- **Backed enums** are sent as their value. A property with several types, such as `Card|Cash`, receives the decoded JSON.
- An unknown type in `as` throws `\InvalidArgumentException`. A value that contains itself, or is nested deeper than 128
  levels, throws `\JsonException`.

## Error handling

A failed call throws a `Dapr\Exceptions\DaprException`:

```php
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;

try {
    $client->state->save('statestore', new \Dapr\State\StateItem('greeting', 'hello'));
} catch (SidecarUnavailable $e) {
    // no answer: the sidecar is down, or the connection was lost
} catch (DaprException $e) {
    $logger->error('Dapr rejected the call', ['status' => $e->getStatusCode(), 'code' => $e->getDaprErrorCode()]);
}
```

`getStatusCode()` returns the HTTP status, `getDaprErrorCode()` the sidecar's code, such as `ERR_STATE_STORE_NOT_FOUND`, and
`getResponseBody()` the whole answer.

| `DaprException` and its subclasses | Meaning | What to do |
| --- | --- | --- |
| `DaprException` | The sidecar answered with an error. | Check the message and the component. |
| `SidecarUnavailable` | No answer arrived. A write or a publish **may have succeeded**. | Repeat only what is safe to repeat. Do not undo the work as if the call had failed. |
| `ConnectionFailed`, a `SidecarUnavailable` | There was no connection, so nothing was sent. | Retry, or [wait for the sidecar](#waiting-for-and-stopping-the-sidecar). |
| `EtagConflict` | Somebody else changed the key since you read it. | Read it again and retry. |
| `SaveStateFailure`, `DeleteStateFailure` | A `StateManager` could not write. The previous exception holds the cause. | After an `EtagConflict`, load the object again and retry. |
| `StaleObjectEtags`, a `SaveStateFailure` | You saved an object twice without loading it in between. | Load it again before the second save. |
| `MalformedResponse` | The answer succeeded but does not have the documented form. | Compare the versions of SDK, sidecar and component. |
| `GrpcException` | The sidecar rejected an operation over gRPC. `status` holds the reason. | For `UNAUTHENTICATED`, check `DAPR_API_TOKEN`. |

Other exceptions of the SDK are not about a call to the sidecar. Like `DaprException`, they implement
`Dapr\Exceptions\DaprThrowable`:

| Exception | Meaning |
| --- | --- |
| `WaitTimedOut` | A workflow did not reach the status in time. It still may. |
| `Http\MalformedPayload` | A payload does not fit the class in `dataAs()`. |
| `Http\ActorBusy` | The actor cannot take a call at the moment. Retry. |
| `KeyNotFound` | An actor state key holds no value. |
| `IllegalStateTransition` | Your code used an object out of order, such as committing a transaction twice. |
| `ObjectCreationFailed` | The SDK could not build a handler, an actor or its state. The message names the missing dependency. |
| `CacheFailure` | The file cache for actor state could not be read or written. The state itself is intact. |
| `TaskCancelled` | The task was cancelled; see [Concurrency](concurrency.md#cancellation). |

An invalid argument throws PHP's `\InvalidArgumentException`, and a value that cannot be encoded a `\JsonException`.

A message of `SidecarUnavailable` can contain the request URI, so do not show it to your users.

## Several calls at the same time

```php
[$user, $cart] = \Dapr\Concurrency\Concurrent::all(
    fn() => $client->state->get('statestore', 'user'),
    fn() => $client->state->get('statestore', 'cart'),
);
```

Every method works like this without promises or callbacks. See [Concurrency](concurrency.md).

## Waiting for and stopping the sidecar

A script that starts together with its sidecar can wait until the sidecar is ready, and shut it down at the end:

```php
$client->sidecar->awaitStarted(retryIntervalMs: 500, maxAttempts: 20); // throws SidecarUnavailable

register_shutdown_function($client->sidecar->createShutdownHandler());
```

`awaitStarted()` returns as soon as the sidecar accepts calls. It does not wait for an app with an `--app-port`: actor types,
subscriptions and input bindings come only once the app listens. So such an app can wait like this before it serves requests, but
must not call actors or workflows yet. A script that needs the app as well repeats `isHealthy()` until it is `true`.

## API stability

The public API follows semantic versioning. Classes in an `Internal` namespace and members marked `@internal` may change in
any release. A new optional parameter does not count as a breaking change, although it breaks a subclass that overrides the
method, so prefer [`FakeSidecar`](testing.md) to subclasses of the client in tests.
