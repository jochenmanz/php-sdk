<?php

declare(strict_types=1);

namespace Illuminate\Contracts\Container {
    // Laravel is optional; these narrow doubles exercise provider registration without installing the framework.
    if (!interface_exists(Container::class)) {
        interface Container extends \ArrayAccess
        {
            public function make($abstract);
        }
    }
}

namespace Illuminate\Support {
    if (!class_exists(ServiceProvider::class)) {
        // @mago-expect lint:single-class-per-file
        class ServiceProvider
        {
            public function __construct(protected $app) {}
        }
    }
}

namespace {
    require_once __DIR__ . '/../vendor/autoload.php';

    if (!function_exists('env')) {
        function env(string $key, mixed $default = null): mixed
        {
            $value = getenv($key);
            return $value === false ? $default : $value;
        }
    }

    use Dapr\Bridge\Laravel\DaprServiceProvider;
    use Dapr\PubSub\PubSubConfiguration;
    use Dapr\PubSub\Subscriptions;
    use PHPUnit\Framework\TestCase;

    // @mago-expect lint:single-class-per-file
    class LaravelProviderTest extends TestCase
    {
        public function testPublishedSubscriptionsAreRegistered(): void
        {
            $config = require __DIR__ . '/../src/Bridge/Laravel/Resources/config/dapr.php';
            self::assertArrayHasKey('subscriptions', $config);
            self::assertArrayNotHasKey('subscripptions', $config);
            $config['subscriptions'][] = [
                'pubsub_name' => 'orders-bus',
                'topic' => 'orders',
                'route' => '/orders',
            ];
            $config['subscriptions'][] = [
                'pubsub_name' => 'orders-bus',
                'topic' => 'returns',
            ];
            $app = $this->createMock(\Illuminate\Contracts\Container\Container::class);
            $repository = new class($config) {
                public function __construct(private array $config) {}

                public function get(string $key, mixed $default = null): mixed
                {
                    $value = ['dapr' => $this->config];
                    foreach (explode('.', $key) as $segment) {
                        if (!is_array($value) || !array_key_exists($segment, $value)) {
                            return $default;
                        }
                        $value = $value[$segment];
                    }
                    return $value;
                }
            };
            $app->method('offsetGet')->with('config')->willReturn($repository);
            $bindings = [];
            $registrar = new class($app, $bindings) implements \ArrayAccess {
                public function __construct(private $app, public array &$bindings) {}

                public function singleton(string $name, callable $factory): void
                {
                    $this->bindings[$name] = $factory;
                }

                public function offsetGet(mixed $offset): mixed { return $this->app[$offset]; }
                public function offsetExists(mixed $offset): bool { return $offset === 'config'; }
                public function offsetSet(mixed $offset, mixed $value): void {}
                public function offsetUnset(mixed $offset): void {}
            };
            $provider = new DaprServiceProvider($registrar);
            (new \ReflectionMethod($provider, 'registerPubSub'))->invoke($provider);
            $pubsub = $bindings[PubSubConfiguration::class]($app);
            $app->method('make')->with(PubSubConfiguration::class)->willReturn($pubsub);
            $subscriptions = $bindings[Subscriptions::class]($app);
            self::assertSame('orders-bus', $subscriptions->subscriptions[0]->pubsubname);
            self::assertSame('orders', $subscriptions->subscriptions[0]->topic);
            self::assertSame('/orders', $subscriptions->subscriptions[0]->route);
            self::assertSame('returns', $subscriptions->subscriptions[1]->route);
        }
    }
}
