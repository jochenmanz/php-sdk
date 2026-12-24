<?php

declare(strict_types=1);

/*
 * The process behind Dapr\Grpc\Internal\Http2\RelayProcess. Its standard input is a socket to the worker.
 */

use Dapr\Exceptions\ConnectionFailed;
use Dapr\Grpc\Internal\Endpoint;
use Dapr\Grpc\Internal\Http2\Dialer;
use Dapr\Grpc\Internal\Http2\Relay;

// The autoloader of the app could start code of the app
spl_autoload_register(static function (string $class): void {
    require __DIR__ . '/../../' . strtr(substr($class, strlen('Dapr\\')), '\\', '/') . '.php';
});
if (function_exists('pcntl_signal')) {
    // These go to all processes of a terminal or service. The worker finishes its work first and then ends this process.
    pcntl_signal(SIGTERM, SIG_IGN);
    pcntl_signal(SIGINT, SIG_IGN);
}
/** @var list<string> $argv */
[, $host, $port, $security, $timeout] = $argv;
$worker = fopen('php://fd/0', 'r+b');
try {
    $sidecar = new Dialer(new Endpoint($host, (int) $port, $security === 'tls'), (float) $timeout)->dial();
} catch (ConnectionFailed $failure) {
    fwrite($worker, strtr($failure->getMessage(), "\n", ' ') . "\n");
    exit(1);
}
fwrite($worker, "\n");
new Relay($sidecar, $worker)->run();
