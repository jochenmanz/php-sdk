# Dapr SDK for PHP

[![All Tests](https://github.com/jochenmanz/php-sdk/actions/workflows/php.yml/badge.svg)](https://github.com/jochenmanz/php-sdk/actions/workflows/php.yml)
[![License: Apache 2.0](https://img.shields.io/badge/License-Apache_2.0-blue.svg)](LICENSE)
[![Discord](https://img.shields.io/discord/778680217417809931?label=Discord&style=flat&logo=discord)](https://bit.ly/dapr-discord)

[Dapr](https://dapr.io/) is a process that runs next to your app and gives it state, messaging, service calls, workflows, actors,
jobs and secrets over one API. Redis, Kafka or a cloud service behind it is a matter of configuration. This SDK is the PHP side:
it calls Dapr and receives what Dapr sends to your app.

```php
#[Subscription('pubsub', 'orders')]
final class OrderHandler implements TopicHandler
{
    public function __construct(private DaprClient $dapr) {}

    public function handle(TopicEvent $event): ?DeliveryStatus
    {
        $order = $event->dataAs(Order::class);
        $this->dapr->state->save('statestore', new StateItem($order->id, $order));

        return DeliveryStatus::Success;
    }
}
```

This class receives every order that is published to the topic `orders`, whatever the message broker is, and stores it, whatever
the database is.

- **Your own classes.** Payloads, state and results of calls become your classes, enums and dates.
- **At home in your framework.** A Symfony bundle, a Laravel provider, and a small host for plain PHP. The only required packages
  are Guzzle and PSR interfaces.
- **Workflows in PHP.** Write a process that survives crashes and waits for days as one function.
- **Fast without promises.** `Concurrent::all()` runs ordinary calls at the same time.
- **Tests without Dapr.** `FakeSidecar` and `WorkflowTester` replace it in unit tests.

## Get started

**[Your first Dapr app](docs/getting-started.md)** takes about ten minutes and needs no knowledge of Dapr. You need PHP 8.5 or
later and Dapr 1.19.

Version 2.0 is not released yet, and `composer require dapr/php-sdk` installs version 1, which has a different API. Install 2.0
from this repository:

```bash
composer config repositories.dapr-php-sdk git https://github.com/jochenmanz/php-sdk
composer require dapr/php-sdk:dev-main
```

A taste of the client:

```php
$client = \Dapr\Client\DaprClient::create(); // finds Dapr by itself; in Symfony and Laravel, inject it

$client->state->save('statestore', new \Dapr\State\StateItem('greeting', 'hello'));
$client->pubsub->publish(pubsubName: 'pubsub', topicName: 'orders', data: ['id' => 1]);
$total = $client->invoke->invoke('billing', 'total', ['order' => 1]); // calls the app "billing"
$id = $client->workflow->schedule('Checkout', input: ['order' => 1]);
```

## Documentation

| I want to... | Guide |
| --- | --- |
| Build my first app | [Your first Dapr app](docs/getting-started.md) |
| Set timeouts and retries, use my own classes, handle errors | [The Dapr client](docs/client.md) |
| Use state, service calls, secrets, bindings, configuration, locks, jobs, encryption, language models, files, search | [Building blocks](docs/building-blocks.md) |
| Publish and receive events | [Pub/sub](docs/pubsub.md) |
| Connect Dapr to Symfony, Laravel or plain PHP | [Hosting the app callbacks](docs/hosting.md) |
| Write a process with several steps | [Workflows](docs/workflows.md) |
| Give many small objects their own state | [Actors](docs/actors.md) |
| Make several calls at the same time, also with Amp, ReactPHP or Swoole | [Concurrency](docs/concurrency.md) |
| Test my code | [Testing](docs/testing.md) |
| Run it on my machine, on a server or on Kubernetes | [Running and deploying](docs/deployment.md) |
| Look up a word | [Glossary](GLOSSARY.md) |
| Upgrade from version 1 | [Upgrade guide](UPGRADE-2.0.md), [changelog](CHANGELOG.md) |

The [examples](examples/README.md) are small apps that you can start.

### For AI coding agents

The package contains a [skill](resources/boost/skills/dapr-php-sdk/SKILL.md) that teaches coding agents to build apps with this
SDK. Laravel Boost finds it with `php artisan boost:install`. For other agents, run `npx skills add jochenmanz/php-sdk`, or copy
`vendor/dapr/php-sdk/resources/boost/skills/dapr-php-sdk` into the skill folder of your agent.

## What is supported

| Building block | Notes |
| --- | --- |
| Service invocation | Call other apps and serve their calls |
| State | Single and bulk, ETags, transactions; queries (alpha) |
| Pub/sub | Single and bulk, dead letters, routing rules; without a web server (alpha) |
| Workflows | Write, run, manage and test them; activities and child workflows in other apps, versions, history and rerun |
| Actors | Host and call them; timers, reminders, reentrancy; without a web server (alpha) |
| Jobs, bindings, secrets | |
| Configuration | Read it and follow its changes |
| Distributed lock, cryptography, conversation | Alpha |
| Binary store, search, vectors | Alpha, new in Dapr 1.19 |

*Alpha* is about the API of Dapr, which may change with a new Dapr version. Schedules for workflows are not supported, because
Dapr 1.19 defines but does not serve them. Some features use gRPC, but none needs the gRPC extension for PHP.

Optional packages and extensions:

- **`ext-curl`** is needed for several calls at the same time, and **`ext-pcntl`** to stop workers cleanly.
- **Symfony** 8.1 or later, **Laravel** 13.
- **`amphp/amp`**, **`react/async`** or **`ext-swoole`** for their event loops, and **`php-di/php-di`** or any PSR-11 container.

## Community

Questions about Dapr are welcome on the [Dapr Discord](https://bit.ly/dapr-discord). To change this SDK, start with
[CONTRIBUTING.md](CONTRIBUTING.md). It continues [`dapr/php-sdk`](https://github.com/dapr/php-sdk) under the
[Apache License 2.0](LICENSE). Report a security problem as described in [SECURITY.md](SECURITY.md), not in a public issue.
