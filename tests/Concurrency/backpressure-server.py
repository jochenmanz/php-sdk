"""Fixture server of StreamBackpressureTest: ONE worker, no threads.

Every request is answered with a 16 MiB body, so the response only goes out as fast as the client reads it: while one
response is not drained, no other connection is served. The first argument is the port.
"""

import sys
from http.server import BaseHTTPRequestHandler, HTTPServer

TOTAL = 16 * 1024 * 1024


class Handler(BaseHTTPRequestHandler):
    def respond(self):
        length = int(self.headers.get("Content-Length", "0"))
        while length > 0:
            length -= len(self.rfile.read(min(length, 65536)))
        self.send_response(200)
        self.send_header("Content-Type", "application/octet-stream")
        self.send_header("Content-Length", str(TOTAL))
        self.end_headers()
        chunk = b"x" * 65536
        for _ in range(TOTAL // len(chunk)):
            self.wfile.write(chunk)

    do_GET = do_PUT = do_POST = respond

    def log_message(self, *args):
        pass

    def handle(self):
        try:
            super().handle()
        except (BrokenPipeError, ConnectionResetError):
            pass


HTTPServer(("127.0.0.1", int(sys.argv[1])), Handler).serve_forever()
