# Serialization and typed responses

Values you send are encoded as JSON. Values you read come back as decoded JSON (`array`), unless you name a type:
`get(..., as: Order::class)`, `getActorState(..., as: Order::class)`, the declared type of a state or
actor-state property, or an actor interface's return type. The SDK then builds that type:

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

$client->state->save(storeName: 'statestore', key: 'order-1', value: $order);          // public properties, as JSON
$order = $client->state->get(storeName: 'statestore', key: 'order-1', as: Order::class);
$total = $client->invoke->invoke('billing', 'total', ['id' => 'order-1'], as: Money::class);
```

`as` takes a class name or a raw type (`array`, the default for state; `mixed`; `string`; `int`; `float`; `bool`).
A missing key gives `null` whatever the type.

- A class with a static `fromArray()` builds itself. Other classes are filled through their constructor parameters,
  then their remaining public properties, recursively. Implement `JsonSerializable` to control a class's JSON.
- A property declared `array` receives the decoded JSON as is; hydrate its elements yourself.
- `DateTimeInterface` values travel as ISO-8601 strings with microseconds; `DateInterval` keeps its sign and
  fractions.
- Date strings hydrate to the specified date class when its constructor accepts the string. A
  `DateTimeInterface` target uses `DateTimeImmutable`.
- Backed enums travel as their value and hydrate from a matching string or integer of the enum's backing type.
  Nullable enum fields also accept `null`. Union-typed fields with multiple non-null types receive the decoded value.
- A type that names no class and no raw type (`array`, `mixed`, `string`, `int`, `float`, `bool`, `object`, `null`)
  throws `\InvalidArgumentException`; values nested deeper than 128 levels, or cyclic,
  throw `\JsonException`.
