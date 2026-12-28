# Examples

Each example is a small app that shows one thing. New to Dapr? Start with
[Your first Dapr app](../docs/getting-started.md).

| Example | Shows |
| --- | --- |
| [quickstart](quickstart) | State, pub/sub and service calls in one file |
| [frameworkless](frameworkless) | Every kind of callback in plain PHP |
| [symfony](symfony) | A Symfony app with an actor and an event handler |
| [laravel-rust](laravel-rust) | A Rust app that calls an actor in a Laravel app |
| [pubsub](pubsub) | A publisher and a subscriber, with and without a web server |
| [actor](actor) | A counter actor, with and without a web server |
| [workflow](workflow) | A workflow that waits for an approval, and how to control it |
| [configuration](configuration) | A worker that follows configuration changes |
| [tracing](tracing) | Two apps whose work appears in one trace, with OpenTelemetry |
| [secrets](secrets) | Reading secrets from a store |

They need PHP 8.5, Composer, Docker and the [Dapr CLI](https://docs.dapr.io/getting-started/install-dapr-cli/), and one of them Rust. Prepare them once,
and run all commands from the root of this repository unless a readme says otherwise:

```bash
dapr init
composer install
```

[run.sh](run.sh) starts every example as its readme describes and checks the result. CI runs it for each change.
