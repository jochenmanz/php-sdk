"""Fixture server of RealLatencyTest: one thread per connection, so calls never queue behind each other.

The last path segment is the state key: `d<ms>` answers after that many milliseconds, `f<ms>` answers a 500 and `u<ms>` a 503 after
them. The first argument is the port.
"""

import hashlib
import re
import sys
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer


class Handler(BaseHTTPRequestHandler):
    def do_GET(self):
        key = self.path.split("?")[0].rsplit("/", 1)[-1]
        match = re.fullmatch(r"([dfu])(\d+)", key)
        if match is None:
            self.send_response(404)
            self.send_header("Content-Length", "0")
            self.end_headers()
            return
        time.sleep(int(match.group(2)) / 1000)
        failing = match.group(1) != "d"
        body = ('{"errorCode":"ERR_BOOM","message":"%s"}' if failing else '{"key":"%s"}') % key
        self.send_response({"f": 500, "u": 503}.get(match.group(1), 200))
        self.send_header("Content-Type", "application/json")
        if not failing:
            self.send_header("Etag", '"1"')
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body.encode())

    def do_POST(self):
        # Echoes the length and SHA-1 of the request body it received, so a test can compare them with what it sent
        length = int(self.headers.get("Content-Length", "0"))
        received = self.rfile.read(length)
        body = '{"length":%d,"sha1":"%s"}' % (len(received), hashlib.sha1(received).hexdigest())
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body.encode())

    do_PUT = do_POST

    def log_message(self, *args):
        pass


class Server(ThreadingHTTPServer):
    request_queue_size = 8192
    daemon_threads = True


Server(("127.0.0.1", int(sys.argv[1])), Handler).serve_forever()
