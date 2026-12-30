#!/usr/bin/env bash
# Builds the hidden primary and the three public servers from the real
# configuration, each in its own network namespace with its real firewall, and
# checks the threats of THREAT-MODEL-DNS-SERVERS.md §5, including stopping the
# servers one by one. Needs Docker, dig, nft, age, openssl and root (nsenter).
set -euo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"
work="$(mktemp -d)"
PUB=10.98.0 PRIV=10.77.0 PUB6=fd98
NGINX="$(sed -n 's/^ *image: \(nginx.*\)$/\1/p' "$here/primary/compose.yaml" | head -n 1)"
SUDO=""; [ "$(id -u)" = 0 ] || SUDO="sudo"
nodes=(primary ns1 ns2 ns3)
declare -A last=([primary]=10 [ns1]=11 [ns2]=12 [ns3]=13)

say() { printf '\n== %s\n' "$*"; }
ok() { printf '   ok: %s\n' "$*"; }
die() { printf '\nFAIL: %s\n' "$*" >&2; exit 1; }
dc() { # dc <node> <compose arguments>
  local node="$1" dir=public; shift
  [ "$node" = primary ] && dir=primary
  COMPOSE_PROJECT_NAME="dnslab-$node" docker compose --env-file "$work/$node/dns.env" -f "$work/$node/$dir/compose.yaml" -f "$work/$node/override.yaml" "$@"
}
cleanup() {
  local code=$?
  if [ "$code" != 0 ]; then for n in "${nodes[@]}"; do [ -d "$work/$n" ] && dc "$n" logs --no-color --tail 25 2>/dev/null || true; done; fi
  for n in "${nodes[@]}"; do [ -d "$work/$n" ] && dc "$n" down -v -t 1 >/dev/null 2>&1 || true; done
  docker rm -f dnslab-net-primary dnslab-net-ns1 dnslab-net-ns2 dnslab-net-ns3 dnslab-app dnslab-other dnslab-bucket >/dev/null 2>&1 || true
  docker network rm dnslab-pub dnslab-priv >/dev/null 2>&1 || true
  $SUDO rm -rf "$work"
  exit "$code"
}
trap cleanup EXIT
# until <seconds> <description> <command...>
until_ok() { local end=$(( SECONDS + $1 )) what="$2"; shift 2; until "$@"; do [ "$SECONDS" -lt "$end" ] || die "$what"; sleep 1; done; ok "$what"; }

say "Keys, certificate and settings"
API_KEY="$(openssl rand -hex 24)"; TSIG="$(openssl rand -base64 32)"
age-keygen -o "$work/age.key" 2>/dev/null
mkdir "$work/tls"
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:P-256 -nodes -days 2 -subj "/CN=lab CA" -keyout "$work/ca.key" -out "$work/ca.crt" 2>/dev/null
cert() { # cert <name> <subjectAltName>
  openssl req -newkey ec -pkeyopt ec_paramgen_curve:P-256 -nodes -subj "/CN=$1" -keyout "$work/tls/$1.key" -out "$work/$1.csr" 2>/dev/null
  openssl x509 -req -in "$work/$1.csr" -CA "$work/ca.crt" -CAkey "$work/ca.key" -days 2 -extfile <(echo "subjectAltName=$2") -out "$work/tls/$1.crt" 2>/dev/null
}
cert api DNS:pdns-api.lab.test
cert bucket "IP:127.0.0.1"
chmod 0755 "$work" "$work/tls"; chmod 0644 "$work"/tls/*

ipv6=1; [ -d /proc/sys/net/ipv6 ] || { ipv6=0; echo "   skipped: this machine has no IPv6"; }
net6=(); [ "$ipv6" = 0 ] || net6=(--ipv6 --subnet "$PUB6::/64")
docker network create --subnet "$PUB.0/24" "${net6[@]}" dnslab-pub >/dev/null
docker network create --internal --subnet "$PRIV.0/24" dnslab-priv >/dev/null
for n in "${nodes[@]}"; do
  i="${last[$n]}"
  mkdir -p "$work/$n/data/state"; cp -r "$here/primary" "$here/public" "$here/host" "$work/$n/"
  chmod -R a+rX "$work/$n"
  {
    [ "$n" = primary ] && echo ROLE=primary || echo ROLE=public
    echo "PRIVATE_IP=$PRIV.$i"; echo "PRIMARY_IP=$PRIV.10"; echo "TSIG_SECRET=$TSIG"; echo XFR_EVERY=3
    if [ "$n" = primary ]; then
      echo "PUBLIC_SERVERS=$PRIV.11 $PRIV.12 $PRIV.13"; echo "APP_PRIVATE_IP=$PRIV.2"; echo "API_KEY=$API_KEY"
      echo "DB_PASSWORD=$(openssl rand -hex 16)"; echo "DB_ROOT_PASSWORD=$(openssl rand -hex 16)"
      echo "DATA_DIR=$work/$n/data"; echo "TLS_DIR=$work/tls"; echo CANARY_EVERY=3
      echo BACKUP_S3_ENDPOINT=https://127.0.0.1:19443; echo BACKUP_S3_BUCKET=dns-backups
      echo BACKUP_S3_ACCESS_KEY_ID=ACCESSKEYFORTEST1; echo BACKUP_S3_SECRET_ACCESS_KEY=secretfortest12345
      echo "BACKUP_AGE_RECIPIENT=$(age-keygen -y "$work/age.key")"
    else
      echo "PUBLIC_IPV4=$PUB.$i"; echo "PUBLIC_IPV6=$PUB6::$i"
    fi
  } > "$work/$n/dns.env"
  services="pdns dnsdist"; [ "$n" = primary ] && services="schema mysql pdns api-proxy canary"
  { echo services:; for s in $services; do printf '  %s: { network_mode: "container:dnslab-net-%s" }\n' "$s" "$n"; done; } > "$work/$n/override.yaml"
  [ "$ipv6" = 1 ] || [ "$n" = primary ] || sed -i 's/  dnsdist: { /&environment: { PUBLIC_IPV6: "" }, /' "$work/$n/override.yaml"
  ip6=(); [ "$ipv6" = 0 ] || ip6=(--ip6 "$PUB6::$i")
  if [ "$n" = primary ]; then
    docker run -d --name "dnslab-net-$n" --network dnslab-priv --ip "$PRIV.$i" "$NGINX" sleep infinity >/dev/null
  else
    docker run -d --name "dnslab-net-$n" --network dnslab-pub --ip "$PUB.$i" "${ip6[@]}" "$NGINX" sleep infinity >/dev/null
    docker network connect --ip "$PRIV.$i" dnslab-priv "dnslab-net-$n"
  fi
  PAXOFI_DNS_BASE="$work/$n" "$here/host/up.sh" firewall-rules > "$work/$n/rules.nft"
  $SUDO nsenter -t "$(docker inspect -f '{{.State.Pid}}' "dnslab-net-$n")" -n nft -f "$work/$n/rules.nft"
done
$SUDO chown 999:999 "$work/primary/data"; mkdir -p "$work/primary/data/mysql" 2>/dev/null || $SUDO mkdir "$work/primary/data/mysql"
$SUDO chown 999:999 "$work/primary/data/mysql"
# The production server's place on the private network, and a stranger there.
docker run -d --name dnslab-app --network dnslab-priv --ip "$PRIV.2" -v "$work/ca.crt:/ca.crt:ro" "$NGINX" sleep infinity >/dev/null
docker run -d --name dnslab-other --network dnslab-priv --ip "$PRIV.66" "$NGINX" sleep infinity >/dev/null
ok "four servers with their firewalls"

api() { # api <method> <path> [body]
  docker exec dnslab-app curl -s --max-time 10 --noproxy '*' --cacert /ca.crt --resolve "pdns-api.lab.test:443:$PRIV.10" -o /dev/null -w '%{http_code}' \
    -X "$1" -H "X-API-Key: ${KEY:-$API_KEY}" -H 'Content-Type: application/json' ${3:+-d "$3"} "https://pdns-api.lab.test/api/v1/servers/localhost$2"
}
q() { local s="$1"; shift; dig "@$s" +time=2 +tries=1 +norecurse "$@" 2>/dev/null || true; }
# Its own name and type for each comparison: the servers cache answers for 20 seconds.
answers() { [ "$(q "$PUB.${last[$1]}" +short "$2" A)" = "$3" ]; }
absent() { q "$PUB.${last[$1]}" "$2" SOA | grep -q 'status: REFUSED'; }
zone() { printf '{"name":"%s.","kind":"Master","nameservers":["ns1.paxofi.cloud.","ns2.paxofi.cloud.","ns3.paxofi.cloud."],"soa_edit_api":"DEFAULT"}' "$1"; }
a() { printf '{"rrsets":[{"name":"%s.","type":"A","ttl":60,"changetype":"REPLACE","records":[{"content":"%s","disabled":false}]}]}' "$1" "$2"; }

say "Start"
for n in "${nodes[@]}"; do (dc "$n" up -d --wait --wait-timeout 120 >"$work/$n/up.log" 2>&1 || { cat "$work/$n/up.log"; exit 1; }) & done
for job in $(jobs -p); do wait "$job" || die "a server did not start"; done
for n in ns1 ns2 ns3; do "$here/check.sh" "$PUB.${last[$n]}" 60 60 >/dev/null || die "$n fails the outside check"; ok "$n passes the outside check"; done
if [ "$ipv6" = 1 ]; then "$here/check.sh" "$PUB6::11" 10 60 >/dev/null || die "ns1 over IPv6"; ok "ns1 answers over IPv6"; fi

say "A customer's zone, the way the application sends it"
[ "$(api POST /zones "$(zone customer.example)")" = 201 ] || die "zone not created"
[ "$(api POST /zones "$(zone customer.example)")" = 409 ] || die "a repeated create is not 409"
[ "$(api PATCH /zones/customer.example "$(a www.customer.example 192.0.2.10)")" = 204 ] || die "record not written"
for n in ns1 ns2 ns3; do until_ok 40 "$n serves the new zone" answers "$n" www.customer.example 192.0.2.10; done
q "$PUB.11" +short customer.example SOA | grep -q '^ns1.paxofi.cloud. hostmaster.paxofi.cloud. ' || die "wrong SOA"
[ "$(api PATCH /zones/customer.example "$(a new.customer.example 192.0.2.11)")" = 204 ] || die "record not changed"
for n in ns1 ns2 ns3; do until_ok 40 "$n serves the change" answers "$n" new.customer.example 192.0.2.11; done

say "What must be refused"
[ "$(KEY=wrong api GET /zones/customer.example)" = 401 ] || die "API accepts a wrong key"
[ "$(api GET /config)" = 404 ] || die "the proxy passes more than zones"
docker exec dnslab-other curl -sk --max-time 3 -o /dev/null "https://$PRIV.10/" && die "a stranger reaches the API"
docker exec dnslab-net-ns1 curl -sk --max-time 3 -o /dev/null "https://$PRIV.10/" && die "a public server reaches the API"
docker exec dnslab-app curl -s --max-time 3 -o /dev/null "http://$PRIV.10:8081/" && die "the API answers without TLS"
ok "API: production server only, with the key, over TLS"
ns() { $SUDO nsenter -t "$(docker inspect -f '{{.State.Pid}}' "dnslab-net-$1")" -n "${@:2}"; }
ns ns1 dig "@$PRIV.10" -p 5300 +time=3 +tries=1 +tcp customer.example AXFR | grep -q SOA && die "unsigned zone copy allowed"
ns ns1 dig "@$PRIV.10" -p 5300 +time=3 +tries=1 +tcp -y "hmac-sha256:transfer:$TSIG" customer.example AXFR | grep -q SOA || die "signed zone copy refused"
ok "zone copies need the signature"
for z in customer.example catalog.paxoficloud.internal; do q "$PUB.11" +tcp "$z" AXFR | grep -q SOA && die "the internet can copy $z"; done
q "$PUB.11" catalog.paxoficloud.internal SOA | grep -q 'status: REFUSED' || die "the zone list is public"
q "$PUB.11" +opcode=NOTIFY customer.example SOA | grep -q 'status: REFUSED' || die "notice from the internet accepted"
q "$PUB.11" +opcode=UPDATE customer.example SOA | grep -q 'status: REFUSED' || die "update from the internet accepted"
q "$PUB.11" CH TXT version.bind | grep -q 'status: REFUSED' || die "version shown"
q "$PUB.11" -p 5300 customer.example SOA | grep -q 'status:' && die "PowerDNS answers the internet directly"
ok "copies, notices, updates, version and PowerDNS itself are closed to the internet"
for n in ns1 ns2 ns3; do dc "$n" exec -T dnsdist env | grep -Eq 'TSIG|KEY|SECRET' && die "$n: dnsdist holds a secret"; done
ok "no secret in the internet-facing container"

say "Rate limit"
read -r normal limited < <(python3 -I - "$PUB.12" <<'PY'
import socket, struct, sys
name = b"".join(bytes([len(p)]) + p for p in b"www.customer.example".split(b".")) + b"\0"
sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
sock.setsockopt(socket.SOL_SOCKET, socket.SO_RCVBUF, 1 << 20)
sock.connect((sys.argv[1], 53))
for n in range(1500):
    sock.send(struct.pack("!6H", n, 0, 1, 0, 0, 0) + name + struct.pack("!2H", 1, 1))
sock.settimeout(2)
normal = limited = 0
try:
    while normal + limited < 1500:
        flags = struct.unpack("!H", sock.recv(512)[2:4])[0]
        if flags & 0x0200:
            limited += 1
        else:
            normal += 1
except TimeoutError:
    pass
print(normal, limited)
PY
)
[ "$normal" -ge 100 ] || die "a source within the limit is not answered ($normal answers)"
[ "$limited" -ge 100 ] || die "no limit after 1500 quick questions ($limited limited, $normal answered)"
ok "one source is limited ($normal answered, $limited told to use TCP)"
answers ns3 www.customer.example 192.0.2.10 || die "another server was affected"

say "Backup"
python3 -I - "$work" <<'PY' &
import http.server, ssl, sys
work = sys.argv[1]
class Bucket(http.server.BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"
    def do_PUT(self):
        assert self.path.startswith("/dns-backups/dns/") and self.headers["Authorization"].startswith("AWS4-HMAC-SHA256")
        open(work + "/uploaded", "wb").write(self.rfile.read(int(self.headers["Content-Length"])))
        self.send_response(200); self.send_header("Content-Length", "0"); self.send_header("Connection", "close"); self.end_headers()
        self.wfile.flush(); self.connection = self.connection.unwrap()
    def log_message(self, *a): pass
server = http.server.HTTPServer(("127.0.0.1", 19443), Bucket)
tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER); tls.load_cert_chain(work + "/tls/bucket.crt", work + "/tls/bucket.key")
server.socket = tls.wrap_socket(server.socket, server_side=True)
server.handle_request()
PY
sleep 1
$SUDO env NO_PROXY=127.0.0.1 no_proxy=127.0.0.1 CURL_CA_BUNDLE="$work/ca.crt" COMPOSE_PROJECT_NAME=dnslab-primary PAXOFI_DNS_BASE="$work/primary" PAXOFI_DNS_COMPOSE_OVERRIDE="$work/primary/override.yaml" "$here/host/backup.sh"
age -d -i "$work/age.key" "$work/uploaded" | gzip -dc > "$work/restored.sql"
grep -q 'www.customer.example' "$work/restored.sql" && grep -q 'sign_zone_transfers' "$work/restored.sql" || die "the backup lacks the records or the signing trigger"
backup_published() { [ "$(q "$PUB.13" +short backup.dns-canary.paxoficloud.com TXT | tr -d '"')" != 0 ]; }
until_ok 60 "encrypted backup reads back, and its time is published" backup_published

say "Losing servers"
dc primary stop -t 1 >/dev/null 2>&1
dc ns1 restart -t 1 >/dev/null 2>&1
until_ok 30 "primary down: a restarted public server still answers" answers ns1 www.customer.example 192.0.2.10
for down in ns1 ns2 ns3; do
  dc "$down" stop -t 1 >/dev/null 2>&1
  for n in ns1 ns2 ns3; do [ "$n" = "$down" ] || answers "$n" www.customer.example 192.0.2.10 || die "$n stopped answering when $down stopped"; done
  answers "$down" www.customer.example 192.0.2.10 && die "$down still answers"
  ok "$down down: the other two answer"
  dc "$down" up -d --wait >/dev/null 2>&1
done
dc primary up -d --wait >/dev/null 2>&1 || die "the primary does not come back"
[ "$(api GET /zones/customer.example)" = 200 ] || die "the primary lost its zones"
dc ns2 down -v -t 1 >/dev/null 2>&1; dc ns2 up -d --wait >/dev/null 2>&1
until_ok 90 "an emptied public server refills itself" answers ns2 www.customer.example 192.0.2.10

say "A name that comes back to another customer (PV-400)"
[ "$(api DELETE /zones/customer.example)" = 204 ] || die "zone not deleted"
[ "$(api POST /zones "$(zone customer.example)")" = 201 ] || die "zone not made again"
[ "$(api PATCH /zones/customer.example "$(a back.customer.example 192.0.2.20)")" = 204 ] || die "record not written"
for n in ns1 ns2 ns3; do
  until_ok 90 "$n serves the new holder's record" answers "$n" back.customer.example 192.0.2.20
  until_ok 40 "$n no longer serves the earlier holder's" answers "$n" www.customer.example ""
done

say "A departed customer"
[ "$(api DELETE /zones/customer.example)" = 204 ] || die "zone not deleted"
for n in ns1 ns2 ns3; do until_ok 90 "$n no longer has the zone" absent "$n" customer.example; done

say "The outside check notices stale data"
dc primary stop -t 1 >/dev/null 2>&1; sleep 12
"$here/check.sh" "$PUB.11" 0 5 >/dev/null 2>&1 && die "stale data passed"
ok "stale data fails the check"
printf '\nAll DNS server tests passed.\n'
