<?php

declare(strict_types=1);

use Dapr\Actors\ActorWorker;

$handler = require __DIR__ . '/handler.php';

ActorWorker::inProcess($handler)->run();
