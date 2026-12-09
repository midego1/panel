#!/usr/bin/env python3
"""A test-only relay in front of the dev OpenBao (Caddy does TLS before it).

It records which requests were made (never values), keeps the one-time tokens
it sees in a root-readable file so the kit can search for them afterwards, and
can misbehave on purpose. The mode is read from <state>/mode:

  pass          relay as is (the default)
  steal         unwrap each token once ourselves before the machine does
  short-ttl     ask for 5 second wrapping tokens and hold the unwrap for 9 seconds
  slow          hold each unwrap for 10 seconds, so the deploy is busy that long
                (the daemon gives OpenBao 15 seconds)
  stale         say each wrapping token was made 10 minutes ago (creation_time),
                so it has run out before the machine gets it
  steal-skew    steal, and date the answer to the unwrap 400 seconds ahead
  steal-nodate  steal, and give the answer to the unwrap a Date no one can read
  swap-wrap     answer a wrapped read with a token made by sys/wrapping/wrap
  swap-path     answer a wrapped read with a token for secret/e2e-decoy instead

Tokens it swapped in are also kept in <state>/swapped.

Never use this outside a throwaway test machine.
"""

import argparse
import datetime
import http.client
import json
import os
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

UNWRAP = "/v1/sys/wrapping/unwrap"
DECOY = "/v1/secret/data/e2e-decoy"
STEALS = ("steal", "steal-skew", "steal-nodate")
HOP = {"connection", "keep-alive", "transfer-encoding", "content-length", "upgrade", "te", "trailer"}
LOCK = threading.Lock()


def append(name, line):
    path = os.path.join(ARGS.state, name)
    with LOCK:
        fd = os.open(path, os.O_WRONLY | os.O_APPEND | os.O_CREAT, 0o600)
        with os.fdopen(fd, "a") as handle:
            handle.write(line + "\n")


def mode():
    try:
        with open(os.path.join(ARGS.state, "mode")) as handle:
            return handle.read().strip() or "pass"
    except OSError:
        return "pass"


def upstream(method, path, headers, body):
    host, port = ARGS.upstream.rsplit(":", 1)
    connection = http.client.HTTPConnection(host, int(port), timeout=30)
    try:
        connection.request(method, path, body=body, headers=headers)
        response = connection.getresponse()
        return response.status, response.getheaders(), response.read()
    finally:
        connection.close()


class Relay(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def relay(self):
        length = int(self.headers.get("Content-Length") or 0)
        body = self.rfile.read(length) if length else None
        headers = {k: v for k, v in self.headers.items() if k.lower() not in HOP}
        wrapping = [k for k in headers if k.lower() == "x-vault-wrap-ttl"]
        token = next((v for k, v in headers.items() if k.lower() == "x-vault-token"), None)
        path = self.path.split("?")[0]
        current = mode()

        if path == UNWRAP and token:
            append("tokens", token)
            if current in STEALS:
                # What a second reader would do. The answer holds the secret: dropped unread.
                upstream("POST", UNWRAP, {"X-Vault-Token": token}, b"{}")
            elif current == "short-ttl":
                time.sleep(9)
            elif current == "slow":
                time.sleep(10)
        if wrapping and current == "short-ttl":
            for name in wrapping:
                headers[name] = "5"

        swapped = None
        reading = wrapping and self.command == "GET" and path.startswith("/v1/secret/data/")
        try:
            if reading and current == "swap-wrap":
                # A token its maker filled with whatever it liked: not a secret, nothing to keep.
                swapped = "sys/wrapping/wrap"
                status, reply_headers, reply = upstream("POST", "/v1/sys/wrapping/wrap", headers, b'{"DB_PASSWORD": "e2e-not-the-secret"}')
            elif reading and current == "swap-path":
                swapped = DECOY
                status, reply_headers, reply = upstream("GET", DECOY, headers, None)
            else:
                status, reply_headers, reply = upstream(self.command, self.path, headers, body)
        except OSError as error:
            status, reply_headers, reply = 502, [], str(error).encode()

        if wrapping and status == 200:
            try:
                answer = json.loads(reply)
                wrap = answer.get("wrap_info") or {}
                if wrap.get("token"):
                    append("tokens", wrap["token"])
                    if swapped:
                        append("swapped", wrap["token"])
                if current == "stale" and wrap.get("creation_time"):
                    made = datetime.datetime.now(datetime.timezone.utc) - datetime.timedelta(minutes=10)
                    wrap["creation_time"] = made.strftime("%Y-%m-%dT%H:%M:%S.%fZ")
                    reply = json.dumps(answer).encode()
            except ValueError:
                pass

        append("requests.log", json.dumps({
            "at": int(time.time()),
            "method": self.command,
            "path": path,
            "status": status,
            "wrapped": bool(wrapping),
            "from": self.headers.get("X-Forwarded-For", ""),
            "mode": current,
            "swapped": swapped,
        }))

        date = self.date_time_string()
        if path == UNWRAP and current == "steal-skew":
            date = self.date_time_string(time.time() + 400)
        elif path == UNWRAP and current == "steal-nodate":
            date = "not a date"
        self.send_response_only(status)
        self.send_header("Date", date)
        for name, value in reply_headers:
            if name.lower() not in HOP and name.lower() not in ("server", "date"):
                self.send_header(name, value)
        self.send_header("Content-Length", str(len(reply)))
        self.end_headers()
        try:
            self.wfile.write(reply)
        except OSError:
            pass  # the caller gave up waiting

    do_GET = do_POST = do_PUT = do_DELETE = do_PATCH = do_LIST = do_HEAD = relay

    def log_message(self, *args):  # requests.log has what we need, without headers
        pass


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--listen", default="127.0.0.1:18201")
    parser.add_argument("--upstream", default="127.0.0.1:18200")
    parser.add_argument("--state", required=True)
    ARGS = parser.parse_args()
    os.makedirs(ARGS.state, mode=0o700, exist_ok=True)
    address, number = ARGS.listen.rsplit(":", 1)
    ThreadingHTTPServer((address, int(number)), Relay).serve_forever()
