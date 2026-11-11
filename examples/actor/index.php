<?php

require_once __DIR__.'/vendor/autoload.php';

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\SapiEmitter;
use Dapr\Client\DaprHttpClient;
use GuzzleHttp\Psr7\ServerRequest;

define('SERVICE', getenv('SERVICE'));
define('SERVICE_ROOT', __DIR__.'/services/'.SERVICE);

// The client the services use to reach their own sidecar.
$sidecar = DaprHttpClient::create([
    'base_uri' => 'http://localhost:'.(getenv('DAPR_HTTP_PORT') ?: '3500'),
    'allow_redirects' => false,
    'headers' => [
        'Accept' => 'application/json',
        'Content-Type' => 'application/json',
    ],
]);

// Each service registers its actors and its own routes on $builder.
$builder = new DaprAppBuilder();
include SERVICE_ROOT.'/index.php';

(new SapiEmitter())->emit($builder->build()->handle(ServerRequest::fromGlobals()));
