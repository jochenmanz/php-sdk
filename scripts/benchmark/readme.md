# Benchmarks

Each script prints the median of several rounds. Look at the CPU time first: other programs on the same machine disturb it less
than the elapsed time. Pass the root of another checkout to compare two versions.

| Script | What it measures |
| --- | --- |
| `client.php [root]` | Calls to a local HTTP server, one after the other and in `Concurrent::all()`, beside the same request with plain cURL |
| `cold.php [root]` | What PHP-FPM does for each request: load the SDK from the opcache, then create a client, make a call or handle an event |
| `actor.php [root]` | Calls to an actor with a small and a large state, without the time of the sidecar |
| `worker.php [root]` | Events that a `TopicWorker` receives over gRPC, hands to the app and confirms |
| `workflow-replay.php [root]` | The replay of a workflow with up to 1,600 finished activities |

Switch the opcache on, as in production, and coverage off:

```bash
php -d opcache.enable_cli=1 -d pcov.enabled=0 scripts/benchmark/client.php
```

`server.php` is the HTTP server that the scripts start. For numbers that mean something, install without dev packages
(`composer install --no-dev`) before you run `cold.php`.

## Where the time goes

`flamegraph.php` shows which functions use the time. It needs the extension
[Excimer](https://github.com/wikimedia/mediawiki-php-excimer) (`pie install wikimedia/excimer` or `pecl install excimer`), which
looks at the running code a thousand times per second and hardly slows it down.

```bash
php scripts/benchmark/flamegraph.php                                     # state->get(); also: save, publish, concurrent, event
php scripts/benchmark/flamegraph.php vendor/bin/phpunit tests/Workflow   # any other script, with its arguments
php scripts/benchmark/flamegraph.php --wall concurrent                   # elapsed time, waiting included, not CPU time
```

It prints the 15 most expensive functions and writes the flamegraph as an HTML file. The text file beside it has the same data
in the format that other tools, such as [speedscope](https://www.speedscope.app), read. If the extension is not in the folder of
the other extensions, put its path into the variable `EXCIMER`.

- Time in a C function counts for the PHP function that calls it. When C calls PHP back, the callback gets the time that C needed
  before. The callbacks of cURL in `CurlAttempt` are cheap, although they look expensive: most of it is cURL sending and receiving.
- Compare percentages within one flamegraph. To see whether a change makes calls faster, use the benchmarks above.
