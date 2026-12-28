<?php

declare(strict_types=1);

/*
 * Emits one response; `FrameworklessHostTest` runs it on PHP's built-in web server.
 */

use Dapr\AppCallback\SapiEmitter;
use GuzzleHttp\Psr7\Response;

require __DIR__ . '/../../vendor/autoload.php';

$emitter = new SapiEmitter();
$response = new Response(202, ['set-cookie' => ['a=1', 'b=2'], 'x-note' => ['one', 'two'], 'content-type' => 'text/x-own'], 'body', reason: 'Queued');
if ($_SERVER['REQUEST_URI'] === '/') {
    setcookie('session', 's'); // as session_start() does before
    $emitter->emit($response);
    exit();
}
while (ob_get_level() > 0) {
    ob_end_clean();
}
$_SERVER['REQUEST_URI'] === '/buffered' && ob_start();
echo 'a warning. ';
$_SERVER['REQUEST_URI'] === '/sent' && flush();
try {
    $emitter->emit($response);
} catch (RuntimeException $refused) {
    echo $refused->getMessage();
}
