<?php

declare(strict_types=1);

/*
 * The app's web server, which `run.php <scenario> web=8` starts with 8 PHP workers and lets the worker dispatch to.
 */

use Dapr\AppCallback\SapiEmitter;
use GuzzleHttp\Psr7\ServerRequest;

defined('STDERR') || define('STDERR', fopen('php://stderr', 'wb'));
require __DIR__ . '/app.php';

(new SapiEmitter())->emit(app(explode(',', getenv('TOPICS') ?: 'load'))->handle(ServerRequest::fromGlobals()));
