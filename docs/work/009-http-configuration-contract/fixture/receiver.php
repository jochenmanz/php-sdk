<?php

declare(strict_types=1);

// The app channel of cfg-receiver: the plain-PHP host path, with a ConfigurationReceiver mounted as the fallback of
// the Dapr app handler. Each typed update is recorded as one JSON line before the handler acts on it. A key that
// contains "-fail" makes the handler throw, so a probe can see the receiver's 500.

require __DIR__ . '/../../../../vendor/autoload.php';

use Dapr\AppCallback\ConfigurationReceiver;
use Dapr\AppCallback\ConfigurationUpdate;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\SapiEmitter;
use GuzzleHttp\Psr7\ServerRequest;

$log = (getenv('RECEIVER_DIR') ?: sys_get_temp_dir()) . '/updates.jsonl';

$receiver = new ConfigurationReceiver('configstore', static function (ConfigurationUpdate $update) use ($log): void {
    $keys = [...array_map(strval(...), array_keys($update->items)), ...$update->deletedKeys];
    file_put_contents(
        $log,
        json_encode([
            'at' => microtime(true),
            'uri' => $_SERVER['REQUEST_URI'],
            'store' => $update->storeName,
            'id' => $update->subscriptionId,
            'items' => array_map(
                static fn($item): array => ['value' => $item->value, 'version' => $item->version],
                $update->items,
            ),
            'deleted' => $update->deletedKeys,
        ], JSON_UNESCAPED_SLASHES)
            . "\n",
        FILE_APPEND | LOCK_EX,
    );

    foreach ($keys as $key) {
        if (str_contains($key, '-fail')) {
            throw new RuntimeException("synthetic failure for {$key}");
        }
    }
});

$handler = new DaprAppBuilder()->fallback($receiver)->build();
new SapiEmitter()->emit($handler->handle(ServerRequest::fromGlobals()));
