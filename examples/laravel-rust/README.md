# A Rust app calls an actor in Laravel

A gateway in Rust reads temperatures and reports them to actors, one for each sensor. The actors are PHP classes in a Laravel app.
Neither app knows where the other one runs: Dapr finds the actor by its type, `Sensor`, and its ID, such as `kitchen`.

```text
gateway (Rust)  ->  its sidecar  ->  sidecar of the Laravel app  ->  Sensor (PHP)
```

| File | What it does |
| --- | --- |
| [Sensor.php](laravel/app/Actors/Sensor.php) | The actor. It counts the readings and keeps the highest one. |
| [SensorInterface.php](laravel/app/Actors/SensorInterface.php) | The methods that other apps can call |
| [Reading.php](laravel/app/Actors/Reading.php), [Summary.php](laravel/app/Actors/Summary.php) | The argument and the result, which travel as JSON |
| [main.rs](gateway/src/main.rs) | The gateway, with the same two types in Rust |

Two files connect Laravel to Dapr: [providers.php](laravel/bootstrap/providers.php) and [config/dapr.php](laravel/config/dapr.php).

You need [Rust](https://www.rust-lang.org/tools/install) 1.88 or later. Start the Laravel app from the directory `laravel`:

```bash
composer install
PHP_CLI_SERVER_WORKERS=8 dapr run --app-id laravel --app-port 8080 -- php artisan serve --port=8080 --no-reload
```

In another terminal, run the gateway from the directory `gateway`:

```bash
dapr run --app-id gateway -- cargo run
```

It prints what the actors answer. The numbers grow with every run, because Dapr keeps the state of the actors:

```text
kitchen: 3 readings, highest 23.0, average 21.0
cellar: 2 readings, highest 12.0, average 11.5
```

Laravel can ask the same actor:

```bash
curl localhost:8080/sensors/kitchen
```

- The names in the JSON must match: `measured_at` in Rust is `measuredAt` in PHP, which `rename_all = "camelCase"` takes care of.
- All readings are sent at the same time. Dapr lets one call at a time into each actor, so none gets lost.
- An actor method has one argument at most. A method without one gets `()` from Rust, which is `null` in JSON.

See [Actors](../../docs/actors.md) and [Laravel](../../docs/integration.md#laravel).
