<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\AppCallback\ConfigurationUpdate;
use Dapr\Configuration\ConfigurationWorker;

$worker = new ConfigurationWorker('configstore', static function (ConfigurationUpdate $update): void {
    foreach ($update->items as $key => $item) {
        echo "{$key} = {$item->value}\n";
    }
    foreach ($update->deletedKeys as $key) {
        echo "{$key} was deleted\n";
    }
}, keys: ['greeting', 'discount']);
$worker->run();
