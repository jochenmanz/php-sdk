<?php

declare(strict_types=1);

// Headless gRPC capability check against the fixture's app-less daprd (gRPC port 52511). Prints each stream message,
// changes the subscribed key after the first one and cancels after the second. Needs ext-grpc and REDIS_CLI.
// Afterwards `GET :52510/v1.0/configuration/configstore/<id>/unsubscribe` answers "does not exist": the sidecar
// removed the subscription when the stream closed.

require __DIR__ . '/../../../../vendor/autoload.php';

use Dapr\Client\Grpc\RuntimeStub;
use Dapr\Proto\Runtime\V1\SubscribeConfigurationRequest;
use Dapr\Proto\Runtime\V1\SubscribeConfigurationResponse;

$redisCli = getenv('REDIS_CLI') ?: throw new RuntimeException('REDIS_CLI is required');
$key = 'grpc-' . bin2hex(random_bytes(4));
$stub = new RuntimeStub('127.0.0.1:52511', [
    'credentials' => Grpc\ChannelCredentials::createInsecure(),
    'grpc.enable_http_proxy' => 0,
]);
$call = $stub->serverStream(
    '/dapr.proto.runtime.v1.Dapr/SubscribeConfiguration',
    new SubscribeConfigurationRequest()
        ->setStoreName('configstore')
        ->setKeys([$key]),
    SubscribeConfigurationResponse::class,
    [],
    ['timeout' => 6_000_000],
);

$n = 0;
foreach ($call->responses() as $response) {
    $items = [];
    foreach ($response->getItems() as $name => $item) {
        $items[$name] = [$item->getValue(), $item->getVersion()];
    }
    echo 'message ', ++$n, ' id=', $response->getId(), ' items=', json_encode($items), "\n";
    if ($n === 1) {
        exec(escapeshellarg($redisCli) . ' -p 52379 set ' . escapeshellarg($key) . " 'g||1'");
    }
    if ($n === 2) {
        $call->cancel();
    }
}
echo 'status ', json_encode($call->getStatus()), "\n";
exec(escapeshellarg($redisCli) . ' -p 52379 del ' . escapeshellarg($key));
