<?php

declare(strict_types=1);

/*
 * The app of tests/Fixtures/workflow-app.php in a Swoole server, as docs/concurrency.md shows. With only one worker process,
 * Swoole would start none to replace it.
 *
 *   APP_API_TOKEN=secret php tests/HostLoops/swoole/server.php <port>
 */

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\Bridge\Swoole\HostLoop;
use Dapr\Concurrency\Concurrent;
use GuzzleHttp\Psr7\ServerRequest;
use Swoole\Http\Request;
use Swoole\Http\Response;

$handler = null;
$server = new Swoole\Http\Server('127.0.0.1', (int) $argv[1]);
$server->set(['worker_num' => 2, 'hook_flags' => 0, 'max_wait_time' => 1]);
$server->on('workerStart', static function () use (&$handler): void {
    echo "worker started\n";
    new HostLoop()->install();
    $handler = new DaprAppBuilder()->workflows(require dirname(__DIR__, 2) . '/Fixtures/workflow-registry.php')->build();
});
$server->on('request', static function (Request $in, Response $out) use (&$handler): void {
    $request = new ServerRequest($in->server['request_method'], $in->server['request_uri'], $in->header, $in->getContent());
    [$response] = Concurrent::all(static fn() => $handler->handle($request));
    $out->status($response->getStatusCode());
    $out->end((string) $response->getBody());
});
$server->start();
