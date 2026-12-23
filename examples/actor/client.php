<?php

declare(strict_types=1);

use Dapr\Actors\ActorProxy;
use Dapr\Client\DaprClient;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/CounterInterface.php';

$client = DaprClient::create();
$counter = new ActorProxy($client->actor)->get(CounterInterface::class, $argv[1] ?? 'customer-7');

$before = $counter->get();
$after = $counter->increment(5);
echo "{$before} + 5 = {$after}\n";
