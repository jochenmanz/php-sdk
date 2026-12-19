<?php

require_once __DIR__.'/vendor/autoload.php';

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\SapiEmitter;
use Dapr\Client\DaprHttpClient;
use GuzzleHttp\Psr7\ServerRequest;

define('SERVICE', getenv('SERVICE'));
define('SERVICE_ROOT', __DIR__.'/services/'.SERVICE);

$sidecar = DaprHttpClient::fromEnvironment();

$builder = new DaprAppBuilder();
include SERVICE_ROOT.'/index.php';

(new SapiEmitter())->emit($builder->build()->handle(ServerRequest::fromGlobals()));
