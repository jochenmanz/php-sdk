<?php

declare(strict_types=1);

$handler = require __DIR__ . '/actors.php';

// Goes on when the sidecar was killed.
while (true) {
    try {
        Dapr\Actors\ActorWorker::inProcess($handler)->run();
        break;
    } catch (Dapr\Exceptions\DaprException) {
        usleep(200_000);
    }
}
