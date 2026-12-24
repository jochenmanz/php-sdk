<?php

declare(strict_types=1);

/**
 * Shared stand-in for the Dapr sidecar's state API with a fixed latency per call, in one non-blocking process
 * (stream_select, no extension): it never serializes requests, so N concurrent calls all take one latency.
 *
 *   php tests/HostLoops/common/fixture.php <port>
 *
 *   GET /v1.0/state/{store}/fail*           fails with 500 after 80 ms
 *   GET /v1.0/state/{store}/slow*           responds after 2 s
 *   GET /v1.0/state/{store}/delay-{ms}-*    responds after {ms} ms (for argument-order checks)
 *   GET /v1.0/state/{store}/*               responds after 0.3 s
 *   GET, POST /v1.0/actors/{type}/{id}/state the state of an actor, after 0.3 s
 *   POST /v1.0/actors/{type}/{id}/method/*  the reentrancy token of the call, after 0.3 s
 *
 * Every response closes the connection, so no keep-alive reuse can distort a measurement.
 */

$server = stream_socket_server('tcp://127.0.0.1:' . (int) ($argv[1] ?? 8080), $errno, $error);
if ($server === false) {
    fwrite(STDERR, "fixture: $error\n");
    exit(1);
}
stream_set_blocking($server, false);

/** @var array<int, array{socket: resource, buffer: string, due: ?float, response: string}> $clients */
$clients = [];

while (true) {
    $read = [$server];
    foreach ($clients as $client) {
        $read[] = $client['socket'];
    }
    $now = microtime(true);
    $dues = array_filter(array_column($clients, 'due'), static fn(?float $due): bool => $due !== null);
    $wait = $dues === [] ? 1.0 : max(0.0, min($dues) - $now);
    $write = $except = null;
    if (@stream_select($read, $write, $except, (int) $wait, (int) (fmod($wait, 1.0) * 1_000_000)) === false) {
        continue;
    }
    foreach ($read as $socket) {
        if ($socket === $server) {
            $accepted = @stream_socket_accept($server, 0);
            if ($accepted !== false) {
                stream_set_blocking($accepted, false);
                $clients[(int) $accepted] = ['socket' => $accepted, 'buffer' => '', 'due' => null, 'response' => ''];
            }
            continue;
        }
        $id = (int) $socket;
        $chunk = fread($socket, 8192);
        if ($chunk === '' || $chunk === false) {
            if (feof($socket)) {
                fclose($socket);
                unset($clients[$id]);
            }
            continue;
        }
        $clients[$id]['buffer'] .= $chunk;
        if ($clients[$id]['due'] === null && isComplete($clients[$id]['buffer'])) {
            [$delay, $clients[$id]['response']] = answer($clients[$id]['buffer']);
            $clients[$id]['due'] = microtime(true) + $delay;
        }
    }
    $now = microtime(true);
    foreach ($clients as $id => $client) {
        if ($client['due'] !== null && $client['due'] <= $now) {
            @fwrite($client['socket'], $client['response']);
            fclose($client['socket']);
            unset($clients[$id]);
        }
    }
}

function isComplete(string $request): bool
{
    [$head, $body] = [...explode("\r\n\r\n", $request, 2), null];

    return $body !== null && (!preg_match('/^Content-Length: (\d+)/im', $head, $m) || strlen($body) >= (int) $m[1]);
}

/** @return array{0: float, 1: string} the latency and the raw HTTP response */
function answerActor(string $actor, string $key, string $body): array
{
    /** @var array<string, array<string, mixed>> $states */
    static $states = [];
    if ($key !== '') {
        $found = array_key_exists($key, $states[$actor] ?? []);

        return [0.3, $found ? response(200, (string) json_encode($states[$actor][$key])) : response(204, '')];
    }
    foreach (json_decode($body, true) as ['request' => $request]) {
        $states[$actor][$request['key']] = $request['value'];
    }

    return [0.3, response(204, '')];
}

/** @return array{0: float, 1: string} the latency and the raw HTTP response */
function answer(string $request): array
{
    $path = (string) parse_url(explode(' ', $request, 3)[1] ?? '/', PHP_URL_PATH);
    if (preg_match('#^/v1\.0/actors/([^/]+/[^/]+)/state/?(.*)$#', $path, $m)) {
        return answerActor($m[1], $m[2], explode("\r\n\r\n", $request, 2)[1]);
    }
    if (preg_match('#^/v1\.0/actors/[^/]+/[^/]+/method/#', $path)) {
        preg_match('/^Dapr-Reentrancy-Id: (.*?)\r$/im', $request, $m);

        return [0.3, response(200, (string) json_encode($m[1] ?? null))];
    }
    if (!preg_match('#^/v1\.0/state/[^/]+/(.+)$#', $path, $m)) {
        return [0.0, response(404, '{}')];
    }
    $key = $m[1];
    if (preg_match('/^delay-(\d+)-/', $key, $delayMatch)) {
        return [(int) $delayMatch[1] / 1000.0, response(200, (string) json_encode(['key' => $key]), '"1"')];
    }

    return match (true) {
        str_starts_with($key, 'fail') => [
            0.08,
            response(500, '{"errorCode":"ERR_STATE_GET","message":"fixture failure"}'),
        ],
        str_starts_with($key, 'slow') => [2.0, response(200, (string) json_encode(['key' => $key]), '"1"')],
        default => [0.3, response(200, (string) json_encode(['key' => $key]), '"1"')],
    };
}

function response(int $status, string $body, ?string $etag = null): string
{
    return (
        "HTTP/1.1 $status X\r\nContent-Type: application/json\r\nContent-Length: "
        . strlen($body)
        . ($etag === null ? '' : "\r\nETag: $etag")
        . "\r\nConnection: close\r\n\r\n"
        . $body
    );
}
