# Dapr PHP SDK - Agent Guide

## Project Overview

This is the official PHP SDK for [Dapr](https://dapr.io/), a portable, event-driven, microservices runtime. The SDK provides PHP developers with tools to interact with Dapr building blocks.

## Architecture

### Core Components

- **`App`** (`src/lib/App.php`): Main application class that implements PSR-15 middleware. Handles routing via nikic/fast-route and dependency injection via php-di.
- **`DaprClient`** (`src/lib/Client/DaprClient.php`): Abstract client class defining all Dapr API operations.
- **`DaprHttpClient`** (`src/lib/Client/DaprHttpClient.php`): HTTP implementation of DaprClient using Guzzle.

### Building Blocks

1. **State Management** (`src/lib/State/`): StateManager, StateItem, TransactionalState
2. **Actors** (`src/lib/Actors/`): Actor base class, ActorProxy, ActorRuntime, ActorConfig
3. **Pub/Sub** (`src/lib/PubSub/`): Topic, Subscription, CloudEvent
4. **Bindings** (`src/lib/Client/HttpBindingTrait.php`): Input/Output bindings
5. **Secrets** (`src/lib/Client/HttpSecretsTrait.php`): Secret store access

### Dependency Injection

Uses `php-di/php-di` with definitions in `src/config.php`. Key container bindings:
- `Dapr\Client\DaprClient` → `DaprHttpClient`
- `Dapr\Serialization\ISerializer` → `Serializer`
- `Dapr\Deserialization\IDeserializer` → `Deserializer`
- `Psr\Log\LoggerInterface` → Monolog Logger

### Client Traits

The `DaprHttpClient` uses traits for modular functionality:
- `HttpStateTrait`: State operations
- `HttpActorTrait`: Actor operations
- `HttpPubSubTrait`: Pub/Sub operations
- `HttpBindingTrait`: Binding operations
- `HttpSecretsTrait`: Secret operations
- `HttpTokenTrait`: API token handling
- `HttpInvokeTrait`: Service invocation

## Code Style

- **Namespace**: `Dapr\` maps to `src/lib/`
- **PSR-4 Autoloading**: Standard PHP autoloading
- **PHP 8.5+**: Uses attributes (#[\Override]), named arguments, union types
- **Visibility**: Uses `protected` properties with constructor promotion
- **Return Types**: Explicit return types on all methods
- **Immutability**: Preference for immutable state where possible

## Testing

### Unit Tests

Location: `tests/`

Run unit tests:
```bash
composer test
# or directly:
./vendor/bin/phpunit -c phpunit.xml --testdox
```

Coverage needs Xdebug or PCOV (neither is a Composer requirement):
```bash
composer test:coverage
```

### Test Structure

- `DaprTests.php`: Base test class providing container setup and mock utilities
- Tests use Guzzle MockHandler for HTTP request mocking
- Each test file focuses on a specific component (StateTest, ActorTest, etc.)
- Fixtures in `tests/Fixtures/` and mocks in `tests/Mocks/`

### Writing Tests

1. Extend `DaprTests` base class
2. Use `get_http_client_stack()` to create mock HTTP responses
3. Use `get_new_client_with_http()` to inject mock HTTP client
4. Test assertions: `assertRequestMethod()`, `assertRequestUri()`, `assertRequestBody()`

### Integration Tests

Requires Docker. Run with:
```bash
make
```

This builds containers, starts Dapr sidecar, and runs full integration tests.

## Linting & Formatting

Static analysis and formatting with Mago:
```bash
composer lint      # Run linter
composer format    # Run formatter
composer analyze   # Run static analysis
# or directly:
mago lint
mago fmt
mago analyze
```

Configuration: `mago.toml`

## Key Dependencies

Runtime (`require`): `guzzlehttp/guzzle`, `guzzlehttp/psr7`, `guzzlehttp/promises`,
`psr/http-message`, `psr/log`.

Optional, listed under `suggest` and installed through `require-dev` for tests:
- `grpc/grpc`, `google/protobuf`, `ext-grpc`: workflow runtime (`src/Workflow/Runtime`, `src/Workflow/Proto`)
- `php-di/php-di`, `psr/container`: `src/Bridge/PhpDi`, `src/Bridge/Psr11`
- `symfony/*`, `illuminate/*`: `src/Bridge/Symfony`, `src/Bridge/Laravel`

Test and example only (`require-dev`, `Dapr\Examples\` in `autoload-dev`): `php-di/php-di`,
`php-di/invoker`, `nikic/fast-route`, `monolog/monolog`, `psr/http-server-middleware`, `phpunit/phpunit`.

## Development Workflow

1. Create feature branch from `main`
2. Write tests first (TDD recommended)
3. Implement changes in `src/lib/`
4. Run `composer test` to verify unit tests pass
5. Run `composer lint` to verify static analysis passes
6. Run `make` for integration tests (requires Docker)
7. Submit PR with clear description

## Common Patterns

### Service Registration
```php
$app = \Dapr\App::create(configure: function(\DI\ContainerBuilder $builder) {
    $builder->addDefinitions([
        'dapr.actors' => [MyActor::class],
        'dapr.subscriptions' => [new Subscription(...)]
    ]);
});
```

### Actor Definition
1. Define interface with `#[DaprType]` attribute
2. Extend `Actor` base class
3. Implement interface methods
4. Register in container

### State Management
```php
$stateManager->saveState('store', new StateItem('key', $value, $consistency));
$value = $stateManager->getState('store', 'key');
```

## Version Requirements

- PHP: ^8.5
- Dapr Runtime: 1.19.0+ (for integration tests)

<!-- CODEGRAPH_START -->
## CodeGraph

In repositories indexed by CodeGraph (a `.codegraph/` directory exists at the repo root), reach for it BEFORE grep/find or reading files when you need to understand or locate code:

- **MCP tool** (when available): `codegraph_explore` answers most code questions in one call — the relevant symbols' verbatim source plus the call paths between them, including dynamic-dispatch hops grep can't follow. Name a file or symbol in the query to read its current line-numbered source. If it's listed but deferred, load it by name via tool search.
- **Shell** (always works): `codegraph explore "<symbol names or question>"` prints the same output.

If there is no `.codegraph/` directory, skip CodeGraph entirely — indexing is the user's decision.
<!-- CODEGRAPH_END -->
