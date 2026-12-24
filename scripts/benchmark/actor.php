<?php

// php actor.php [project root]: CPU time of actor calls in the app, with a sidecar in memory
declare(strict_types=1);

use Dapr\Actors\Actor;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\DaprClient;
use Dapr\Client\Internal\Transport\SidecarTransport;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;

require ($argv[1] ?? dirname(__DIR__, 2)) . '/vendor/autoload.php';

final class CartState
{
    public array $items = [];
    public ?DateTimeImmutable $created = null;
    public float $total = 0.0;
    public string $price = '';
    public int $count = 0;
    public bool $paid = false;
    public ?string $note = null;
    public array $tags = [];
    public mixed $extra = null;
    public string $owner = '';
}

#[ActorInterface]
interface CartApi
{
    public function nothing(): void;

    public function read(): int;

    public function change(): void;

    public function changeItem(): void;
}

final class Cart extends Actor implements CartApi
{
    public function nothing(): void {}

    public function read(): int
    {
        return $this->state(CartState::class)->count;
    }

    public function change(): void
    {
        $this->state(CartState::class)->count++;
    }

    public function changeItem(): void
    {
        $this->state(CartState::class)->items[0]['price'] += 1;
    }
}

/** Answers every read at once and accepts every write. */
final readonly class SidecarInMemory implements SidecarTransport
{
    /** @param array<string, string> $state JSON by key */
    public function __construct(
        private array $state,
    ) {}

    public function request(string $method, string $path, array $options = []): PromiseInterface
    {
        return Create::promiseFor(
            $method === 'GET'
                ? new Response(200, ['Content-Type' => 'application/json'], $this->state[basename($path)])
                : new Response(204),
        );
    }
}

/** Microseconds of CPU time that this process has used. */
$cpu = static function (): float {
    $usage = getrusage();

    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1e6 + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
};
foreach ([10 => 200, 10_000 => 5] as $items => $times) {
    $state = [
        'items' => array_map(static fn(int $i): array => ['sku' => "sku-{$i}", 'price' => (1.5 * $i) + 0.25], range(1, $items)),
        'created' => '2026-01-01T10:00:00.123456+02:00',
        'total' => 19.99,
        'price' => '19.90',
        'count' => 1,
        'paid' => true,
        'note' => 'note',
        'tags' => ['a', 'b'],
        'extra' => ['x' => 1.25],
        'owner' => 'ada',
    ];
    $app = new DaprAppBuilder()
        ->daprClient(DaprClient::over(new SidecarInMemory(array_map(json_encode(...), $state))))
        ->actors(['Cart' => Cart::class])
        ->build();
    foreach (['nothing', 'read', 'change', 'changeItem'] as $method) {
        $rounds = [];
        for ($round = 0; $round < 10; ++$round) {
            $started = $cpu();
            for ($i = 0; $i < $times; ++$i) {
                $status = $app->handle(new ServerRequest('PUT', "/actors/Cart/1/method/{$method}", [], 'null'))->getStatusCode();
                $status < 300 || throw new LogicException("{$method}() got status {$status}");
            }
            $rounds[] = ($cpu() - $started) / $times;
        }
        array_shift($rounds); // it loads the classes
        sort($rounds);
        printf("%6d items in the state, %-12s %9.0f us CPU\n", $items, "{$method}()", $rounds[4]);
    }
}
