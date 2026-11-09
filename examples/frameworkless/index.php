<?php

declare(strict_types=1);

/**
 * Frameworkless bootstrap example.
 *
 * Shows how to wire the Dapr SDK without a framework:
 * - Container setup
 * - Process-level error handling (owned by host, not the library)
 * - Request handling and response emission
 *
 * For framework integrations (Symfony/Laravel), these concerns
 * are handled by the framework's own lifecycle.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Examples\App;
use DI\ContainerBuilder;
use Psr\Log\LogLevel;

// 1. Build the container
$builder = new ContainerBuilder();
$builder->addDefinitions(__DIR__ . '/../config.php');
// Add your own service definitions here:
// $builder->addDefinitions([...]);
$container = $builder->build();

// 2. Process-level error handling (host concern, not library)
/** @var string $logLevel */
$logLevel = $container->get('dapr.log.level');

$errorLevel = match ($logLevel) {
    LogLevel::DEBUG, LogLevel::INFO, LogLevel::NOTICE => E_ALL,
    LogLevel::WARNING => E_ALL ^ E_NOTICE ^ E_USER_NOTICE,
    default => E_ERROR | E_USER_ERROR,
};

error_reporting($errorLevel);
// @mago-expect lint:no-ini-set
ini_set('display_errors', '0');
set_error_handler(
    function (int $errNo, string $errStr, string $errFile, int $errLine) use ($container): false {
        if (!(error_reporting() & $errNo)) {
            return false;
        }

        $emitter = $container->get(\Dapr\Examples\SapiEmitter::class);
        $psr17 = $container->get(\GuzzleHttp\Psr7\HttpFactory::class);
        $middleware = $container->get(\Dapr\Middleware\HttpMiddlewareConfiguration::class);

        $body = $psr17->createStream(json_encode([
            'errorCode' => 'Exception',
            'message' => match (true) {
                (bool) (E_WARNING & $errNo) => 'WARNING',
                (bool) (E_NOTICE & $errNo) => 'NOTICE',
                (bool) (E_ERROR & $errNo) => 'ERROR',
                default => 'OTHER',
            } . ': ' . $errStr,
            'file' => $errFile,
            'line' => $errLine,
        ]));

        $response = $psr17->createResponse(500)->withBody($body);

        foreach ($middleware->responseMiddleware as $mw) {
            $response = $mw->response($response);
        }

        $emitter->emit($response);
        die();
    },
    $errorLevel,
);

// 3. Get the app and run
$app = $container->get(App::class);
$app->setEmitter($container->get(\Dapr\Examples\SapiEmitter::class));

$app->get('/', fn() => ['status' => 'ok']);
$app->start();
