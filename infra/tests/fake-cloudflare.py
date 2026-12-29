"""A stand-in for the few Cloudflare API calls the deploy token needs. It refuses
to delete a token that a policy still admits, and logs every change in order."""
import json, os, sys, uuid
from datetime import datetime, timedelta, timezone
from http.server import BaseHTTPRequestHandler, HTTPServer
from urllib.parse import urlparse

port_file, events = sys.argv[1], sys.argv[2]
ACCOUNT, ZONE = "a" * 32, "b" * 32
store = {"service_tokens": {}, "policies": {}}
now = lambda **d: (datetime.now(timezone.utc) + timedelta(**d)).strftime("%Y-%m-%dT%H:%M:%SZ")


class Api(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def reply(self, status, result):
        ok = status < 400
        body = json.dumps({"success": ok, "errors": [] if ok else [{"code": 1, "message": result}], "messages": [],
                           "result": result if ok else None,
                           "result_info": {"page": 1, "per_page": 20, "count": 1, "total_count": 1, "total_pages": 1}}).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def handle_call(self):
        parts = urlparse(self.path).path.strip("/").split("/")
        data = json.loads(self.rfile.read(int(self.headers.get("Content-Length") or 0)) or b"{}")
        if parts[0] == "zones":
            zone = {"id": ZONE, "name": "paxofi.com", "status": "active", "account": {"id": ACCOUNT, "name": "test"}}
            return self.reply(200, zone if len(parts) > 1 else [zone])
        if parts[:3] != ["accounts", ACCOUNT, "access"] or parts[3] not in store:
            return self.reply(404, "not part of this test")
        kind, table = parts[3], store[parts[3]]
        item = parts[4] if len(parts) > 4 else None
        if item and item not in table:
            return self.reply(404, "not found")
        if self.command == "GET":
            return self.reply(200, table[item] if item else list(table.values()))
        if self.command == "DELETE":
            if kind == "service_tokens" and item in json.dumps(store["policies"]):
                self.event("REFUSED delete of a token in use")
                return self.reply(409, "token is in use")
            del table[item]
            self.event(f"delete {kind}")
            return self.reply(200, {"id": item})
        if kind == "policies" and item and os.path.exists(events + ".refuse-policy"):
            return self.reply(400, "policy refused")
        new = {**(table[item] if item else {}), **data, "id": item or str(uuid.uuid4()), "updated_at": now()}
        shown = new
        if kind == "service_tokens" and not item:
            new |= {"client_id": uuid.uuid4().hex + ".access", "expires_at": now(days=90), "created_at": now()}
            shown = {**new, "client_secret": uuid.uuid4().hex}
        table[new["id"]] = new
        self.event(f"{'update' if item else 'create'} {kind}")
        self.reply(200, shown)

    def event(self, text):
        with open(events, "a") as f:
            f.write(text + "\n")

    do_GET = do_POST = do_PUT = do_PATCH = do_DELETE = handle_call


server = HTTPServer(("127.0.0.1", 0), Api)
with open(port_file, "w") as f:
    f.write(str(server.server_port))
server.serve_forever()
