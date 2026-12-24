<?php

declare(strict_types=1);

/*
 * The same actor with plain state, with today's ActorState and with the alternative, and one that calls them back.
 */

use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorProxy;
use Dapr\Actors\ActorState;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\Actors\PlainState;
use Dapr\Actors\ReentrantConfig;
use Dapr\Actors\TrackingState;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Client\DaprClient;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Client\SidecarConfig;
use Dapr\Client\Transport\CurlTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;

require_once __DIR__ . '/../vendor/autoload.php';

final class Address
{
    public string $city = '';
}

final class Cart
{
    public array $items = [];
    public ?Address $address = null;
    public ?DateTimeImmutable $created = null;
    public float $total = 0.0;
    public string $price = '0.00';
    public int $count = 0;
    public bool $paid = false;
    public ?string $note = null;
    public array $tags = [];
    public mixed $extra = null;
}

final class CartToday extends ActorState
{
    public array $items = [];
    public ?Address $address = null;
    public ?DateTimeImmutable $created = null;
    public float $total = 0.0;
    public string $price = '0.00';
    public int $count = 0;
    public bool $paid = false;
    public ?string $note = null;
    public array $tags = [];
    public mixed $extra = null;
}

final class CartTracking extends TrackingState
{
    public array $items = [];
    public ?Address $address = null;
    public ?DateTimeImmutable $created = null;
    public float $total = 0.0;
    public string $price = '0.00';
    public int $count = 0;
    public bool $paid = false;
    public ?string $note = null;
    public array $tags = [];
    public mixed $extra = null;
}

#[ActorInterface]
interface CartApi
{
    public function nothing(): void;

    public function fill(int $size): void;

    public function readOne(): int;

    public function readAll(): array;

    public function changeOne(): void;

    public function changeAll(int $number): void;

    public function changeInside(): void;

    public function deleteSome(): void;

    /** Waits before it returns, so that the caller can disturb the save. */
    public function changeTwo(int $value): void;

    public function outer(string $mode): array;

    public function inner(string $mode): array;
}

#[ActorInterface]
interface RelayApi
{
    public function back(array $to): ?array;

    public function writeIntoCart(): void;
}

trait CartMethods
{
    public static ?object $leaked = null;

    abstract private function cart(): Cart|CartToday|CartTracking;

    public function nothing(): void {}

    public function fill(int $size): void
    {
        $cart = $this->cart();
        $address = new Address();
        $address->city = 'Köln';
        $cart->items = array_map(static fn(int $i): array => ['sku' => "sku-{$i}", 'price' => 1.5 * $i], range(1, $size));
        $cart->address = $address;
        $cart->created = new DateTimeImmutable('2026-01-01T10:00:00.123456+02:00');
        $cart->total = 19.99;
        $cart->price = '19.90';
        $cart->count = 1;
        $cart->paid = true;
        $cart->note = 'note';
        $cart->tags = ['a', 'b'];
        $cart->extra = ['x' => 1.25];
    }

    public function readOne(): int
    {
        return $this->cart()->count;
    }

    public function readAll(): array
    {
        $cart = $this->cart();

        return [
            count($cart->items), $cart->address?->city, $cart->created?->format('c u'), $cart->total, $cart->price, $cart->count,
            $cart->paid, $cart->note, $cart->tags, $cart->extra,
        ];
    }

    public function changeOne(): void
    {
        $this->cart()->count++;
    }

    public function changeAll(int $number): void
    {
        $cart = $this->cart();
        $address = new Address();
        $address->city = "city {$number}";
        $cart->items = [...$cart->items, $number];
        $cart->address = $address;
        $cart->created = $cart->created->modify('+1 second');
        $cart->total += 0.1;
        $cart->price .= '1';
        $cart->count += 1;
        $cart->paid = !$cart->paid;
        $cart->note .= 'x';
        $cart->tags = [...$cart->tags, 'c'];
        $cart->extra = [$number, ...$cart->tags];
    }

    public function changeInside(): void
    {
        $cart = $this->cart();
        $cart->items[] = ['sku' => 'inside', 'price' => 0.3];
        $cart->address->city = 'Bonn';
    }

    public function deleteSome(): void
    {
        $cart = $this->cart();
        unset($cart->note, $cart->count);
    }

    public function changeTwo(int $value): void
    {
        $cart = $this->cart();
        $cart->count = $value;
        $cart->total = (float) $value;
        self::$leaked = $cart;
        $signal = getenv('SIGNAL_FILE');
        file_put_contents("{$signal}.ready", '');
        while (!file_exists("{$signal}.go")) {
            Concurrent::delay(0.0005);
        }
        touch("{$signal}.saving");
    }

    public function outer(string $mode): array
    {
        $cart = $this->cart();
        $cart->count = 77;
        $cart->address = $cart->address ?? new Address();
        try {
            $inner = new ActorProxy($this->actors)->get(RelayApi::class, 'relay-' . $this->id, 'Relay')
                ->back([$this->getActorReference()->getActorType(), $this->id, $mode]);
        } catch (DaprException $failure) {
            $inner = ['failed' => $failure->getCode()];
        }

        return ['inner' => $inner, 'after' => [$cart->count, $cart->note, $cart->address?->city]];
    }

    public function inner(string $mode): array
    {
        $cart = $this->cart();
        $seen = $cart->count;
        $cart->note = 'inner';
        $address = new Address();
        $address->city = 'inner';
        $cart->address = $address;

        return $mode === 'fail' ? throw new RuntimeException('inner failed on purpose') : ['seen' => $seen];
    }
}

final class PlainCartActor extends AbstractActor implements CartApi
{
    use PlainState;
    use CartMethods;

    public function __construct(
        string $id,
        private readonly ActorHandler $actors,
    ) {
        parent::__construct($id);
    }

    private function cart(): Cart
    {
        return $this->state(Cart::class);
    }
}

final class TodayCartActor extends AbstractActor implements CartApi
{
    use CartMethods;

    public function __construct(
        string $id,
        private readonly ActorHandler $actors,
        private readonly CartToday $state,
    ) {
        parent::__construct($id);
    }

    private function cart(): CartToday
    {
        return $this->state;
    }
}

final class TrackingCartActor extends AbstractActor implements CartApi
{
    use CartMethods;

    public function __construct(
        string $id,
        private readonly ActorHandler $actors,
        private readonly CartTracking $state,
    ) {
        parent::__construct($id);
    }

    private function cart(): CartTracking
    {
        return $this->state;
    }
}

final class RelayActor extends AbstractActor implements RelayApi
{
    public function __construct(
        string $id,
        private readonly ActorHandler $actors,
    ) {
        parent::__construct($id);
    }

    #[\Override]
    public function back(array $to): ?array
    {
        [$type, $id, $mode] = $to;

        return new ActorProxy($this->actors)->get(CartApi::class, $id, $type)->inner($mode);
    }

    /** Changes the cart of `changeTwo()` while that one is being saved. */
    #[\Override]
    public function writeIntoCart(): void
    {
        Concurrent::delay(0.3);
        // Inside a value, because today's version and the alternative refuse an assignment
        $cart = PlainCartActor::$leaked ?? TrackingCartActor::$leaked;
        $cart->tags[] = 'late';
    }
}

/** Counts the calls to Dapr and writes the errors to a file. */
final class CountingLogger extends AbstractLogger
{
    public int $reads = 0;
    public int $writes = 0;

    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $line = (string) $message . ' ' . json_encode($context, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->reads += (int) preg_match('#"GET".*/state/|GET [^ ]*/state/#', $line);
        $this->writes += (int) preg_match('#"POST".*/state"|POST [^ ]*/state\b#', $line);
        if ($level !== 'debug') {
            $values = array_filter($context, is_scalar(...));
            $text = strtr((string) $message, array_combine(array_map(static fn($k) => "{{$k}}", array_keys($values)), $values));
            file_put_contents((string) getenv('APP_LOG'), "{$level}: {$text}\n", FILE_APPEND);
        }
    }
}

/** Writes how long each call to an actor took, and its calls to Dapr. */
final readonly class TimedHandler implements RequestHandlerInterface
{
    public function __construct(
        private RequestHandlerInterface $app,
        private CountingLogger $counter,
    ) {}

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        [$reads, $writes, $start] = [$this->counter->reads, $this->counter->writes, hrtime(true)];
        $response = $this->app->handle($request);
        if (preg_match('#^/actors/([^/]+)/[^/]+/method/([^/]+)$#', $request->getUri()->getPath(), $match) === 1) {
            file_put_contents((string) getenv('TIMES_LOG'), json_encode([
                $match[1], $match[2], (hrtime(true) - $start) / 1e6,
                $this->counter->reads - $reads, $this->counter->writes - $writes,
            ]) . "\n", FILE_APPEND);
        }

        return $response;
    }
}

$logger = new CountingLogger();
$transport = new CurlTransport(SidecarConfig::fromEnvironment(), timeout: 20.0, logger: $logger);

return new TimedHandler(
    new DaprAppBuilder()
        ->transport($transport)
        ->logger($logger)
        ->actorConfig(new ActorConfig(
            ['Plain' => PlainCartActor::class, 'Today' => TodayCartActor::class, 'Tracking' => TrackingCartActor::class, 'Relay' => RelayActor::class],
            reentrantConfig: new ReentrantConfig(),
            keepActive: getenv('KEEP_ACTIVE') === '1',
        ))
        ->build(),
    $logger,
);
