"""Fixture server for CurlTransportTest: answers with exact bytes.

The last path segment names the answer in ANSWERS, or `?answer=` does. `busy-then-ok` gives the first answer once per path
and the second from then on. Any other path answers with the received request in base64.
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
    "refused": b'HTTP/1.1 400 Bad Request\r\nContent-Length: 50\r\n\r\n{"errorCode":"ERR_STORE","message":"not found: s"}',
    "busy": b"HTTP/1.1 503 Service Unavailable\r\nContent-Length: 0\r\n\r\n",
    "moved": b"HTTP/1.1 302 Found\r\nLocation: /elsewhere\r\nContent-Length: 0\r\n\r\n",
    "unmodified": b"HTTP/1.1 304 Not Modified\r\nEtag: x\r\n\r\n",
    "gzip": b"HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: %d\r\n\r\n" % len(PACKED) + PACKED,
    "trailer": b"HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nTrailer: X-T\r\n\r\n3\r\nabc\r\n0\r\nX-T: 1\r\n\r\n",
    "informed": b"HTTP/1.1 103 Early Hints\r\nLink: </x>\r\n\r\nHTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok",
    "folded": b"HTTP/1.1 200 OK\r\nX-Long: a\r\n b\r\nContent-Length: 2\r\n\r\nok",
    "bad-status": b"HTTP/1.1 999 What\r\nContent-Length: 2\r\n\r\nok",
    "no-http": b"SSH-2.0-OpenSSH_9.9\r\n",
    "silent": b"",
    "half-head": b"HTTP/1.1 200 OK\r\nContent-Le",
    "half-body": b"HTTP/1.1 200 OK\r\nContent-Length: 9\r\n\r\nabc",
    "late": (b"", 0.15, b"HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\ntrue"),
    "slow-head": (b"HTTP/1.1 200 OK\r\n", 1.0, b""),
    "was-closed": b"HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\n\r\n",
    "slow-body": (b"HTTP/1.1 200 OK\r\nContent-Length: 9\r\n\r\nabc", 1.0, b""),
}


served = set()


def choose(path):
    named = re.search(r"[?&]answer=([\w-]+)", path)
    name = named[1] if named else path.split("?")[0].rsplit("/", 1)[-1]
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
    if special(connection, head.split(b"\r\n")[0]):
        return
    if b"\r\nexpect: 100-continue" in head.lower():
        connection.sendall(b"HTTP/1.1 100 Continue\r\n\r\n")
    if b"\r\ntransfer-encoding: chunked" in head.lower():
        while not body.endswith(b"0\r\n\r\n"):
            body += connection.recv(65536)
    length = re.search(rb"\r\ncontent-length: *(\d+)", head, re.I)
    while length and len(body) < int(length[1]):
        body += connection.recv(65536)
    answer = choose(head.split(b" ")[1].decode())
    if answer is None:
        echo = base64.b64encode(head + b"\r\n\r\n" + body)
        answer = b"HTTP/1.1 200 OK\r\nContent-Length: %d\r\n\r\n" % len(echo) + echo
    if isinstance(answer, tuple):
        connection.sendall(closes(answer[0]))
        time.sleep(answer[1])
        connection.sendall(closes(answer[2]))
    else:
        connection.sendall(closes(answer))


def closes(answer):
    """Says that the connection ends, as it does. cURL could otherwise send the next request into it, and get no answer."""
    return re.sub(rb"^(HTTP/1\.1 [2-9].*?\r\n)", rb"\1Connection: close\r\n", answer, count=1, flags=re.M)


def read_all(connection):
    size = 0
    while True:
        try:
            piece = connection.recv(65536)
        except socket.timeout:
            return size
        if not piece:
            return -1
        size += len(piece)


def special(connection, line):
    """Exchanges that are more than one answer to one request. Returns whether it was one."""
    if line.startswith(b"CONNECT "):  # a proxy whose tunnel leads nowhere
        connection.sendall(b"HTTP/1.1 200 Connection established\r\n\r\n")
    elif line.endswith(b"/trickle HTTP/1.1"):
        connection.sendall(b"HTTP/1.1 200 OK\r\nContent-Length: 8\r\n\r\n")
        for _ in range(4):
            time.sleep(0.1)
            connection.sendall(b"ab")
    elif line.endswith(b"/early HTTP/1.1"):  # answers before it has read the body
        connection.sendall(b"HTTP/1.1 200 OK\r\nConnection: close\r\n\r\n")
        connection.settimeout(0.15)
        connection.sendall(b"%d more bytes" % read_all(connection))
    elif line.endswith(b"/abandoned HTTP/1.1"):  # remembers whether the client closes the connection
        connection.sendall(b"HTTP/1.1 200 OK\r\nContent-Length: 99\r\n\r\nabc")
        connection.settimeout(1.0)
        if read_all(connection) == -1:
            ANSWERS["was-closed"] = ANSWERS["ok"]
    else:
        return False
    return True


def closing(connection):
    with connection:
        try:
            serve(connection)
        except OSError:
            pass


listener = socket.create_server(("127.0.0.1", int(sys.argv[1])), backlog=8192)
while True:
    threading.Thread(target=closing, args=(listener.accept()[0],), daemon=True).start()
