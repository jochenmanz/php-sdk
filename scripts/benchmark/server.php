<?php

// php server.php <port> [delay in ms]: answers every HTTP/1.1 request with a small JSON document, on kept-alive connections.
declare(strict_types=1);

[$port, $delay] = [(int) $argv[1], ((float) ($argv[2] ?? 0)) / 1000];
$listener = stream_socket_server("tcp://127.0.0.1:{$port}") ?: exit(1);
$body = '{"greeting":"hello","count":3}';
$answer =
    "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nEtag: 1\r\nTraceparent: 00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01\r\n"
    . "Date: Wed, 01 Jan 2025 00:00:00 GMT\r\nContent-Length: " . strlen($body) . "\r\n\r\n{$body}";
$clients = $buffers = $due = [];
while (true) {
    $read = [$listener, ...$clients];
    $none = null;
    $wait = $due === [] ? null : max(0, min(array_column($due, 0)) - microtime(true));
    stream_select($read, $none, $none, $wait === null ? null : 0, $wait === null ? null : (int) ($wait * 1e6));
    foreach ($read as $socket) {
        if ($socket === $listener) {
            $client = stream_socket_accept($listener);
            stream_set_blocking($client, false);
            $clients[(int) $client] = $client;
            $buffers[(int) $client] = '';
            continue;
        }
        $id = (int) $socket;
        $data = fread($socket, 65_536);
        if ($data === '' || $data === false) {
            if (feof($socket)) {
                fclose($socket);
                unset($clients[$id], $buffers[$id]);
            }
            continue;
        }
        $buffers[$id] .= $data;
        while (($end = strpos($buffers[$id], "\r\n\r\n")) !== false) {
            $length = preg_match('/\r\ncontent-length: *(\d+)/i', substr($buffers[$id], 0, $end), $match) === 1 ? (int) $match[1] : 0;
            if (strlen($buffers[$id]) < $end + 4 + $length) {
                break;
            }
            $buffers[$id] = substr($buffers[$id], $end + 4 + $length);
            $due[] = [microtime(true) + $delay, $id];
        }
    }
    foreach ($due as $key => [$at, $id]) {
        if ($at > microtime(true)) {
            continue;
        }
        unset($due[$key]);
        if (isset($clients[$id])) {
            fwrite($clients[$id], $answer);
        }
    }
}
