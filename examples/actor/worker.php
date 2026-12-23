<?php

/*
 * Hosts the same counter actor over a stream instead of a web server.
 */

require_once __DIR__.'/vendor/autoload.php';

use Dapr\Actors\ActorWorker;
use Dapr\AppCallback\DaprAppBuilder;

$builder = new DaprAppBuilder();
include __DIR__.'/services/actor/index.php';

ActorWorker::inProcess($builder->build())->run();
