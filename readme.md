# Dapr SDK for PHP

[![All Tests](https://github.com/jochenmanz/php-sdk/actions/workflows/php.yml/badge.svg)](https://github.com/jochenmanz/php-sdk/actions/workflows/php.yml)
[![License: Apache 2.0](https://img.shields.io/badge/License-Apache_2.0-blue.svg)](LICENSE)
[![Discord](https://img.shields.io/discord/778680217417809931?label=Discord&style=flat&logo=discord)](https://bit.ly/dapr-discord)

[Dapr](https://dapr.io/) gives an app state, messaging, service calls, actors, jobs and secrets through a sidecar
process, so your code does not depend on Redis, Kafka or a cloud provider. This SDK is how a PHP app uses it.

```php
#[Subscription('pubsub', 'orders')]
final class OrderHandler implements TopicHandler
{
    public function __construct(private DaprClient $dapr) {}

    public function handle(TopicEvent $event): ?DeliveryStatus
    {
        $order = $event->dataAs(Order::class);
        $this->dapr->state->save('statestore', new StateItem($order->id, $order));

        return DeliveryStatus::SUCCESS;
    }
}
```

- **Both directions.** A client for the sidecar's APIs, and a PSR-15 handler for its callbacks: events, jobs, bindings,
  invoked methods and actors.
- **Typed.** Payloads, state and actor calls arrive as your own classes, enums and dates.
- **Concurrent without promises.** `Concurrent::all()` runs blocking-looking calls at the same time on one thread.
- **At home in your framework.** A Symfony bundle, a Laravel provider, or plain PHP without a container. The only
  dependencies are Guzzle and PSR interfaces, with no PHP extension to build.
- **Workflows in PHP.** Write durable workflows as generator functions and serve them from a worker, without any PHP
  extension.
- **Testable.** `FakeSidecar` keeps state and records events in memory, so unit tests need no Dapr.

**Know before you choose:** it requires PHP 8.5 and targets Dapr 1.19. Events arrive as callbacks over HTTP, not as
streams. [What is supported](#what-is-supported)
has the details.

# Installation

2.0 is not released yet: `composer require dapr/php-sdk` installs the older 1.x, which has a different API. Install 2.0
from this repository:

```bash
composer config repositories.dapr-php-sdk vcs https://github.com/jochenmanz/php-sdk
composer require dapr/php-sdk:dev-main
```

Integrations need packages your app usually has already:

- `Dapr\Bridge\Symfony` and `Dapr\Bridge\Laravel`: the framework's own components.
- `Dapr\Bridge\PhpDi`: `php-di/php-di`. `Dapr\Bridge\Psr11`: any PSR-11 container.
- `Dapr\Bridge\Amp`, `Dapr\Bridge\React` and `Dapr\Bridge\Swoole`: `amphp/amp`, `react/async` with
  `react/event-loop`, or `ext-swoole`. They drive the concurrency scheduler from the host event loop.

It continues [`dapr/php-sdk`](https://github.com/dapr/php-sdk) 1.x under the [Apache License 2.0](LICENSE).
[UPGRADE-2.0.md](UPGRADE-2.0.md) describes the move from 1.x, the [changelog](CHANGELOG.md) every change.

- Community: [Dapr Discord](https://bit.ly/dapr-discord)
- Other Dapr SDKs: [docs.dapr.io/developing-applications/sdks](https://docs.dapr.io/developing-applications/sdks/)

## For AI coding agents

[`resources/boost/skills/dapr-php-sdk`](resources/boost/skills/dapr-php-sdk/SKILL.md) is a skill that teaches an agent
what to build with this SDK and how. It ships with the package.

- **Laravel Boost** finds it in the installed package: `php artisan boost:install`.
- **Other agents:** `npx skills add jochenmanz/php-sdk`, or copy the folder into your agent's skill directory, for example
  `cp -r vendor/dapr/php-sdk/resources/boost/skills/dapr-php-sdk .claude/skills/`.

# Where to start

| I want to... | Start here |
| --- | --- |
| See a whole app in 40 lines | [`examples/quickstart`](examples/quickstart/index.php) |
| Call Dapr from PHP: state, pub/sub, invoke, bindings, secrets, configuration, locks, jobs, crypto, conversation | [Creating a Dapr Client](docs/client.md#creating-a-dapr-client) |
| Receive pub/sub events, input bindings, jobs or actor calls from the sidecar | [Hosting the app callbacks](docs/hosting.md#hosting-the-app-callbacks), with [Symfony](docs/hosting.md#symfony) or [Laravel](docs/hosting.md#laravel) |
| Host actors, or call them | [Actors](docs/actors.md#actors), [Calling an Actor](docs/actors.md#calling-an-actor) |
| Write, run and steer workflows | [Workflows](docs/workflows.md) |
| Store binary objects, search documents or query vectors | [Alpha data APIs](docs/building-blocks.md#alpha-data-apis) |
| Test code that uses Dapr | [Testing code that uses the client](docs/client.md#testing-code-that-uses-the-client) |
| Run it locally, or on Kubernetes | [Running and deploying](docs/deployment.md) |
| Handle failures | [Error handling](docs/client.md#error-handling) |
| Upgrade from `dapr/php-sdk` 1.x | [UPGRADE-2.0.md](UPGRADE-2.0.md) |
| Contribute or run the tests | [CONTRIBUTING.md](CONTRIBUTING.md) |

## What is supported

| Building block | Status | Notes |
| --- | --- | --- |
| Service invocation (call and serve) | Supported | HTTP |
| State: CRUD, bulk, ETags, consistency, transactions | Supported | |
| State query | Supported | Dapr alpha API (`/v1.0-alpha1/state/.../query`) |
| Pub/sub: publish, bulk publish, subscriptions (bulk, dead letter, routing rules) | Supported | Callback subscriptions |
| Bindings, secrets, metadata, health, shutdown | Supported | |
| Configuration: get, register, unsubscribe | Supported | HTTP registration with app callbacks (`ConfigurationReceiver`), which need an app channel |
| Configuration: subscribe (SSE stream) | Not supported | Deprecated `subscribe()` throws `ConfigurationStreamUnsupported`, because Dapr 1.19 answers with a finite registration instead of a stream |
| Distributed lock | Supported | Dapr alpha API (`/v1.0-alpha1/lock`) |
| Cryptography: encrypt, decrypt, streams | Supported | Dapr alpha API (`/v1.0-alpha1/crypto`) |
| Jobs (schedule, get, delete, callbacks) | Supported | |
| Conversation (LLM) | Supported | Dapr alpha API (`/v1.0-alpha2/conversation`) |
| Actors: host and typed client proxies | Supported | |
| Workflows: write and run them, manage instances | Supported | Workers use gRPC and need no PHP extension |
| Workflow history, listing, rerun and schedules | Not supported | Dapr offers them over gRPC only |
| Binary store, search, vector | Supported | Dapr 1.19 alpha APIs; provider capabilities vary |

# Quick start

```php
$client = \Dapr\Client\DaprClient::create();   // finds the sidecar through DAPR_HTTP_ENDPOINT / DAPR_HTTP_PORT

$client->state->save('statestore', new \Dapr\State\StateItem('greeting', 'hello'));
$greeting = $client->state->get('statestore', 'greeting')->value;
$client->pubsub->publish(pubsubName: 'pubsub', topicName: 'orders', data: ['id' => 1]);
$order = $client->invoke->invoke('orders', 'orders/create', ['item' => 'book']);
```

Every call throws a `Dapr\Exceptions\DaprException` on failure; run several calls at the same time with
`Concurrent::all()` or take the first with `Concurrent::race()` (streamed methods block the group, see
[Concurrency](docs/concurrency.md#what-still-blocks)). By default a call times out after 60 seconds and is not retried;
`DaprClient::create(timeout: 10.0, retries: 3)` changes both.
[`examples/quickstart`](examples/quickstart/index.php) is a complete app that also receives events and serves a method.
From the repository root, with the Dapr CLI and default components installed (`dapr init`), run:

```bash
PHP_CLI_SERVER_WORKERS=16 dapr run --app-id quickstart --app-port 8080 -- php -S 127.0.0.1:8080 examples/quickstart/index.php
```

In another terminal, try `curl -X POST localhost:8080/order -d '{"item":"book"}'` or
`dapr invoke --app-id quickstart --method order --data '{"item":"pen"}'`.

# Documentation

| Guide | Covers |
| --- | --- |
| [The Dapr client](docs/client.md) | Configuration, timeouts, retries, logging, errors, async calls, serialization & typed hydration, test fakes, API stability |
| [Building blocks](docs/building-blocks.md) | Service invocation, state, secrets, bindings, configuration, locks, jobs, cryptography, conversation, binary store, search, vector |
| [Pub/sub](docs/pubsub.md) | Publishing, callback subscriptions, bulk delivery, routing rules |
| [Hosting the app callbacks](docs/hosting.md) | Plain-PHP host, Symfony bundle (including Messenger, Lock, Cache), Laravel provider, configuration updates |
| [Running and deploying](docs/deployment.md) | Local development, web servers, Kubernetes, tokens, health |
| [Actors](docs/actors.md) | Defining, hosting and calling actors; timers, reminders, typed proxies |
| [Concurrency](docs/concurrency.md) | `Concurrent::all()`, `Concurrent::race()` and `delay()`, cancellation, what still blocks, context capture, driving a host event loop (Amp, ReactPHP, Swoole) |
| [Workflows](docs/workflows.md) | Writing workflows and activities, workers, retries, determinism, managing instances |
| [Glossary](GLOSSARY.md) | The words this SDK and its guides use, and the ones that are easy to mix up |
| [UPGRADE-2.0.md](UPGRADE-2.0.md) | Moving from `dapr/php-sdk` 1.x |

# Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for the unit and integration tests and the examples.
