#!/usr/bin/env bash
# Proves the ZAP Cloudflare Access hook (zap-hooks.py) before it meets real
# staging. Two local stub sites stand in for Access:
#   A (the scan target) answers 403 to any request without the right
#     CF-Access-Client-Id and CF-Access-Client-Secret, as strict service token
#     authentication does, and its page links and embeds site B;
#   B is another origin that must never receive either header.
# Checks: a scan with the right token passes and every request to A carried
# both headers; none reached B; a scan with a wrong secret fails instead of
# passing on 403 pages. The token values here are throwaway test strings.
#   deploy/staging/test-zap-access.sh   (needs Docker and python3)
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
work="$(mktemp -d)"
port_a=18081
port_b=18082
pids=()
fail() { echo "FAIL: $*" >&2; exit 1; }

cleanup() {
  status=$?
  for pid in "${pids[@]}"; do kill "$pid" 2>/dev/null || true; done
  [ "$status" -ne 0 ] && tail -n 30 "$work"/zap-*/zap.log 2>/dev/null
  rm -rf "$work"
  exit "$status"
}
trap cleanup EXIT

client_id="zap-test-$(date +%s).access"
client_secret="$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')"

cat > "$work/stub.py" <<'PY'
import json, os, sys
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

port, other_port, log_path, guarded = int(sys.argv[1]), sys.argv[2], sys.argv[3], sys.argv[4] == "1"
want = (os.environ["STUB_CLIENT_ID"], os.environ["STUB_CLIENT_SECRET"])
page = ("<!doctype html><html lang=en><head><title>stub</title></head><body>"
        "<a href='/next'>next</a> <a href='http://127.0.0.1:%s/elsewhere'>elsewhere</a>"
        "<img alt='' src='http://127.0.0.1:%s/pixel'></body></html>" % (other_port, other_port)).encode()

class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def _answer(self, body=True):
        got = (self.headers.get("CF-Access-Client-Id"), self.headers.get("CF-Access-Client-Secret"))
        with open(log_path, "a") as log:
            log.write(json.dumps({"path": self.path, "ok": got == want,
                                  "any": any(v is not None for v in got)}) + "\n")
        status = 403 if guarded and got != want else 200
        self.send_response(status)
        self.send_header("Content-Type", "text/html; charset=utf-8")
        self.send_header("Content-Length", str(len(page)))
        self.end_headers()
        if body:
            self.wfile.write(page)

    def do_GET(self):
        self._answer()

    def do_HEAD(self):
        self._answer(body=False)

    def do_POST(self):
        self._answer()

ThreadingHTTPServer(("127.0.0.1", port), Handler).serve_forever()
PY

export STUB_CLIENT_ID="$client_id" STUB_CLIENT_SECRET="$client_secret"
python3 -I "$work/stub.py" "$port_a" "$port_b" "$work/a.log" 1 & pids+=("$!")
python3 -I "$work/stub.py" "$port_b" "$port_b" "$work/b.log" 0 & pids+=("$!")
for _ in $(seq 1 20); do
  curl -s -o /dev/null "http://127.0.0.1:$port_b/" && break
  sleep 0.5
done
code="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$port_a/")"
[ "$code" = 403 ] || fail "stub A should refuse a request without the token (got $code)"
: > "$work/a.log"; : > "$work/b.log"

origin="http://127.0.0.1:$port_a"

echo "--- scan with the right token"
CF_ACCESS_ORIGIN="$origin" CF_ACCESS_CLIENT_ID="$client_id" CF_ACCESS_CLIENT_SECRET="$client_secret" \
  "$here/zap-scan.sh" "$origin/" "$work/zap-good" || fail "the scan with the right token did not pass"
total_a="$(wc -l < "$work/a.log")"
bad_a="$(grep -c '"ok": false' "$work/a.log" || true)"
total_b="$(wc -l < "$work/b.log")"
leaked_b="$(grep -c '"any": true' "$work/b.log" || true)"
echo "site A: $total_a request(s), $bad_a without the token; site B: $total_b request(s), $leaked_b with a token header"
[ "$total_a" -ge 2 ] || fail "ZAP sent too few requests to the target ($total_a)"
[ "$bad_a" -eq 0 ] || fail "$bad_a request(s) to the target lacked the token headers"
[ "$leaked_b" -eq 0 ] || fail "the token headers reached another origin"
grep -q 'admitted ZAP' "$work/zap-good/zap.log" || fail "the hook did not confirm admission"

echo "--- scan with a wrong secret must fail"
if CF_ACCESS_ORIGIN="$origin" CF_ACCESS_CLIENT_ID="$client_id" CF_ACCESS_CLIENT_SECRET="wrong-$client_secret" \
  "$here/zap-scan.sh" "$origin/" "$work/zap-wrong" >"$work/wrong.out" 2>&1; then
  fail "a scan that Access refused passed"
fi
grep -q 'did not admit ZAP' "$work/zap-wrong/zap.log" || { cat "$work/wrong.out"; fail "the refused scan failed for another reason"; }

echo "--- the report says whose page an alert is on"
mkdir -p "$work/bin"
cat > "$work/bin/docker" <<'SH'
#!/usr/bin/env bash
# Stands in for ZAP: writes a report with one alert on the target and two on another host.
for arg in "$@"; do case "$arg" in *:/zap/wrk:rw) out="${arg%%:/zap/wrk:rw}" ;; esac; done
cat > "$out/zap.json" <<'JSON'
{"site": [
  {"@host": "Shop.example.test", "alerts": [{"riskcode": "2", "riskdesc": "Medium (High)", "count": "1", "name": "Ours", "pluginid": "1", "instances": []}]},
  {"@host": "widget.example.test", "alerts": [
    {"riskcode": "2", "riskdesc": "Medium (Low)", "count": "4", "name": "Theirs", "pluginid": "2", "instances": []},
    {"riskcode": "3", "riskdesc": "High (Low)", "count": "1", "name": "Theirs too", "pluginid": "3", "instances": []}]}
]}
JSON
SH
chmod +x "$work/bin/docker"
env -u CF_ACCESS_ORIGIN -u GITHUB_STEP_SUMMARY PATH="$work/bin:$PATH" "$here/zap-scan.sh" "https://shop.example.test/" "$work/zap-hosts" > "$work/hosts.out" \
  || { cat "$work/hosts.out"; fail "an alert on another host failed the scan"; }
grep -q "$(printf 'our site\tOurs')" "$work/hosts.out" || { cat "$work/hosts.out"; fail "our own alert is not marked as ours"; }
grep -q "$(printf 'widget.example.test\tTheirs')" "$work/hosts.out" || { cat "$work/hosts.out"; fail "another host's alert is not named with its host"; }
grep -q '(1 Medium alert type(s) reported; 1 on other hosts' "$work/hosts.out" || { cat "$work/hosts.out"; fail "the Medium counts mix our site with other hosts"; }

echo "OK: ZAP sends the Access token to the scanned origin only, and a refused scan fails"
