<?php

declare(strict_types=1);

/*
 * The app handler with the actor, shared by the web server (index.php) and the worker (worker.php).
 */

use Dapr\AppCallback\DaprAppBuilder;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/CounterInterface.php';
require_once __DIR__ . '/CounterState.php';
require_once __DIR__ . '/Counter.php';

return new DaprAppBuilder()->actors(['Counter' => Counter::class])->build();
