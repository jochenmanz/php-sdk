# Dapr SDK for PHP

[![All Tests](https://github.com/jochenmanz/php-sdk/actions/workflows/php.yml/badge.svg)](https://github.com/jochenmanz/php-sdk/actions/workflows/php.yml)
[![License: Apache 2.0](https://img.shields.io/badge/License-Apache_2.0-blue.svg)](LICENSE)
[![Discord](https://img.shields.io/discord/778680217417809931?label=Discord&style=flat&logo=discord)](https://bit.ly/dapr-discord)

A PHP SDK for [Dapr](https://dapr.io/): a client for the Dapr building blocks listed under [What is supported](#what-is-supported),
actors, workflow management, and a PSR-15 handler
for the sidecar's callbacks, with optional Symfony and Laravel integration. It requires PHP 8.5 and targets Dapr 1.19.

This library is licensed under the [Apache License 2.0](LICENSE). It continues
[`dapr/php-sdk`](https://github.com/dapr/php-sdk) 1.x; to upgrade, follow [UPGRADE-2.0.md](UPGRADE-2.0.md). Changes
are listed in the [changelog](CHANGELOG.md).

- Community: [Dapr Discord](https://bit.ly/dapr-discord)
- Other Dapr SDKs: [docs.dapr.io/developing-applications/sdks](https://docs.dapr.io/developing-applications/sdks/)

For a released 2.0 build, install with Composer. To test this unreleased branch, run `composer install` in the checkout.

```bash
composer require dapr/php-sdk:^2.0
```

The package only requires Guzzle and the PSR interfaces it uses. Integrations are optional and
installed on demand:

- `Dapr\Bridge\PhpDi`: `php-di/php-di`. `Dapr\Bridge\Psr11`: any PSR-11 container.
- `Dapr\Bridge\Symfony` and `Dapr\Bridge\Laravel`: the Symfony or Laravel components you already use.
- `Dapr\Bridge\Amp`, `Dapr\Bridge\React` and `Dapr\Bridge\Swoole`: `amphp/amp`, `react/async` with
  `react/event-loop`, or `ext-swoole`; they drive the concurrency scheduler from the host event loop.

| I want to... | Start here |
| --- | --- |
| See a whole app in 40 lines | [`examples/quickstart`](examples/quickstart/index.php) |
| Call Dapr from PHP: state, pub/sub, invoke, bindings, secrets, configuration, locks, jobs, crypto, conversation | [Creating a Dapr Client](docs/client.md#creating-a-dapr-client) |
| Receive pub/sub events, input bindings, jobs or actor calls from the sidecar | [Hosting the app callbacks](docs/hosting.md#hosting-the-app-callbacks), with [Symfony](docs/hosting.md#symfony) or [Laravel](docs/hosting.md#laravel) |
| Host actors, or call them | [Actors](docs/actors.md#actors), [Calling an Actor](docs/actors.md#calling-an-actor) |
| Manage workflow instances | [Workflows](docs/workflows.md) |
| Store binary objects, search documents or query vectors | [Alpha data APIs](docs/building-blocks.md#alpha-data-apis) |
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
| Workflow management | Supported | HTTP lifecycle operations only. Run workers separately. |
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
dapr run --app-id quickstart --app-port 8080 -- php -S 127.0.0.1:8080 examples/quickstart/index.php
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
| [Actors](docs/actors.md) | Defining, hosting and calling actors; timers, reminders, typed proxies |
| [Concurrency](docs/concurrency.md) | `Concurrent::all()`, `Concurrent::race()` and `delay()`, cancellation, what still blocks, context capture, driving a host event loop (Amp, ReactPHP, Swoole) |
| [Workflows](docs/workflows.md) | Manage instances hosted by an external worker |
| [Glossary](GLOSSARY.md) | The words this SDK and its guides use, and the ones that are easy to mix up |
| [UPGRADE-2.0.md](UPGRADE-2.0.md) | Moving from `dapr/php-sdk` 1.x |

# Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for the unit and integration tests and the examples.
