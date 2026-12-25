#!/usr/bin/env python3
"""Local TLS stream for tests/linux-push.php. Never uses a real account."""
import http.server
import json
import os
from pathlib import Path
import ssl
import subprocess
import time


HOME = Path.home()
TOPIC = "test-room"
PATH = f"/{TOPIC}/json"
OPEN = {"event": "open", "topic": TOPIC}
FIRST = {"event": "message", "topic": TOPIC, "message": "Test Ω", "id": "one"}
SECOND = {**FIRST, "id": "two", "message": "After reconnect"}


class Handler(http.server.BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_GET(self):
        self.server.attempts += 1
        n = self.server.attempts
        authorized = self.headers.get("Authorization") == "Bearer " + os.environ["SURFACE_NTFY_TOKEN"]
        expected = PATH if n <= 6 else PATH + "?since=one"
        correct = self.path == expected
        with (HOME / "requests.jsonl").open("a") as out:
            print(json.dumps(dict(attempt=n, authorized=authorized, expectedPath=correct)), file=out)
        if not correct or not authorized:
            self.send_error(403)
            return
        if n == 2:
            self.send_response(302)
            self.send_header("Location", "/forbidden")
            self.end_headers()
            return
        if n == 3:
            self.send_error(403)
            return
        self.send_response(200)
        self.send_header("Content-Type", "application/x-ndjson")
        self.send_header("Connection", "close")
        self.end_headers()
        if n in (1, 5):
            # Leave registration pending until the app closes or its open
            # deadline fires. No event should be delivered in the meantime.
            (HOME / f"waiting-{n}").touch()
            self.wait_for_close(f"cancelled-{n}")
            return
        if n == 4:
            # A message alone does not acknowledge the subscription.
            self.line({**FIRST, "id": "early"})
            return
        self.line(OPEN)
        if n == 6:
            self.wfile.write(b"not-json\n")
            self.line({**FIRST, "id": "foreign", "topic": "unrelated"})
            self.line({**FIRST, "id": "invalid!"})
            self.line(FIRST)
            self.line(FIRST)
            self.wfile.write(b"x" * 65537 + b"\n")
            return
        if n == 7:
            self.line(FIRST)
            self.line(SECOND)
            # Keep the last connection open while the host closes its window.
            self.wait_for_close("closed")

    def wait_for_close(self, marker):
        self.connection.settimeout(15)
        try:
            if self.connection.recv(1) == b"":
                (HOME / marker).touch()
        except (ConnectionResetError, ssl.SSLEOFError):
            (HOME / marker).touch()

    def line(self, value):
        self.wfile.write(json.dumps(value).encode() + b"\n")


def certificate():
    def run(*args):
        subprocess.run(["openssl", *args], check=True, timeout=15, stdin=subprocess.DEVNULL,
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)

    run("req", "-x509", "-newkey", "rsa:2048", "-noenc", "-sha256", "-days", "1",
        "-subj", "/CN=Private test authority", "-keyout", "ca.key", "-out", "ca.pem",
        "-addext", "basicConstraints=critical,CA:TRUE", "-addext", "keyUsage=critical,keyCertSign,cRLSign",
        "-addext", "subjectKeyIdentifier=hash")
    run("req", "-newkey", "rsa:2048", "-noenc", "-sha256", "-subj", "/CN=127.0.0.1",
        "-keyout", "host.key", "-out", "host.csr")
    Path("ext").write_text("subjectAltName=IP:127.0.0.1\nbasicConstraints=critical,CA:FALSE\n"
                           "keyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\n"
                           "subjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid:always\n")
    run("x509", "-req", "-in", "host.csr", "-CA", "ca.pem", "-CAkey", "ca.key", "-CAcreateserial",
        "-out", "host.pem", "-extfile", "ext", "-sha256", "-days", "1")
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain("host.pem", "host.key")
    return context


if __name__ == "__main__":
    os.umask(0o077)
    if HOME != Path.cwd() or not (HOME / "fixture").is_file() or (HOME / "ca.key").exists():
        raise SystemExit("Expected a new temporary home")
    with http.server.HTTPServer(("127.0.0.1", 0), Handler) as server:
        server.socket = certificate().wrap_socket(server.socket, server_side=True)
        server.attempts = 0
        server.timeout = 1
        end = time.monotonic() + 75
        (HOME / "port").write_text(str(server.server_port))
        while time.monotonic() < end and not (HOME / "closed").exists():
            server.handle_request()
