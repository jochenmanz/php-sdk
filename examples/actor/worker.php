<?php

declare(strict_types=1);

use Dapr\Actors\ActorWorker;

ActorWorker::inProcess(require __DIR__ . '/handler.php')->run();
