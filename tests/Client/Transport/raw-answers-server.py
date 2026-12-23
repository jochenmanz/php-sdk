"""Fixture server for CurlTransportTest: answers with exact bytes.

The last path segment names the answer in ANSWERS. `busy-then-ok` gives the first answer once per path and the second from
then on. Any other path answers with the received request in base64.
The first CLI argument is the port.
"""

import base64
import re
import socket
import sys
import threading
import time
import zlib


def gzip(data):
    packer = zlib.compressobj(wbits=31)
    return packer.compress(data) + packer.flush()


PACKED = gzip(b'{"packed":true}')
ANSWERS = {
    "ok": b'HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nEtag: "1"\r\nX-Two: a\r\nX-Two:b \r\nX-Empty:\r\nContent-Length: 7\r\n\r\n{"a":1}',
    "empty": b"HTTP/1.1 204 No Content\r\n\r\n",
    "http10": b"HTTP/1.0 200 Fine\r\nConnection: close\r\n\r\nold",
    "no-reason": b"HTTP/1.1 200\r\nContent-Length: 2\r\n\r\nhi",
    "refused": b'HTTP/1.1 400 Bad Request\r\nContent-Length: 50\r\n\r\n{"errorCode":"ERR_STORE","message":"not found: s"}',
    "conflict": b"HTTP/1.1 409 Conflict\r\nContent-Length: 0\r\n\r\n",
    "broken": b"HTTP/1.1 500 Internal Server Error\r\nContent-Length: 4\r\n\r\noops",
    "busy": b"HTTP/1.1 503 Service Unavailable\r\nContent-Length: 0\r\n\r\n",
    "moved": b"HTTP/1.1 302 Found\r\nLocation: /elsewhere\r\nContent-Length: 0\r\n\r\n",
    "unmodified": b"HTTP/1.1 304 Not Modified\r\nEtag: x\r\n\r\n",
    "gzip": b"HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: %d\r\n\r\n" % len(PACKED) + PACKED,
    "chunked": b"HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n2\r\nde\r\n0\r\n\r\n",
    "trailer": b"HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nTrailer: X-T\r\n\r\n3\r\nabc\r\n0\r\nX-T: 1\r\n\r\n",
    "informed": b"HTTP/1.1 103 Early Hints\r\nLink: </x>\r\n\r\nHTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok",
    "folded": b"HTTP/1.1 200 OK\r\nX-Long: a\r\n b\r\nContent-Length: 2\r\n\r\nok",
    "bad-status": b"HTTP/1.1 999 What\r\nContent-Length: 2\r\n\r\nok",
    "no-http": b"SSH-2.0-OpenSSH_9.9\r\n",
    "silent": b"",
    "half-head": b"HTTP/1.1 200 OK\r\nContent-Le",
    "half-body": b"HTTP/1.1 200 OK\r\nContent-Length: 9\r\n\r\nabc",
    "slow-head": (b"HTTP/1.1 200 OK\r\n", 1.0),
    "interrupted": (b"", 0.05),
    "slow-body": (b"HTTP/1.1 200 OK\r\nContent-Length: 9\r\n\r\nabc", 1.0),
}


served = set()


def choose(path):
    name = path.split("?")[0].rsplit("/", 1)[-1]
    first, _, later = name.partition("-then-")
    if later:
        name = later if path in served else first
        served.add(path)
    return ANSWERS.get(name)


def serve(connection):
    received = b""
    while b"\r\n\r\n" not in received:
        piece = connection.recv(65536)
        if not piece:
            return
        received += piece
    head, body = received.split(b"\r\n\r\n", 1)
    length = re.search(rb"\r\ncontent-length: *(\d+)", head, re.I)
    while length and len(body) < int(length[1]):
        body += connection.recv(65536)
    answer = choose(head.split(b" ")[1].decode())
    if answer is None:
        echo = base64.b64encode(head + b"\r\n\r\n" + body)
        answer = b"HTTP/1.1 200 OK\r\nContent-Length: %d\r\n\r\n" % len(echo) + echo
    if isinstance(answer, tuple):
        connection.sendall(answer[0])
        time.sleep(answer[1])
    else:
        connection.sendall(answer)


def closing(connection):
    with connection:
        try:
            serve(connection)
        except OSError:
            pass


listener = socket.create_server(("127.0.0.1", int(sys.argv[1])), backlog=128)
while True:
    threading.Thread(target=closing, args=(listener.accept()[0],), daemon=True).start()
