#!/usr/bin/env bash
# Tests roll.sh's order and stops with a stand-in for tofu and the outside
# check. A real rollout needs real servers; this proves the decisions.
set -euo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"
lab="$(mktemp -d)"
trap 'rm -rf "$lab"' EXIT
mkdir "$lab/bin" "$lab/infra"
cp "$here/roll.sh" "$here/error-summary.sh" "$lab/infra/"

# State: files named after existing servers (state-attachment: the primary's
# volume attachment). $lab/pending: servers OpenTofu wants to create or, if
# they exist, to replace. $lab/protected: servers with delete protection on.
cat > "$lab/bin/tofu" <<'T'
#!/usr/bin/env bash
set -euo pipefail
cmd="$1"; shift
target=all; replace=none
for a in "$@"; do case "$a" in
  -target=hcloud_server.public*) target="$(sed -E 's/.*\["(.*)"\].*/\1/' <<<"$a")" ;;
  -target=*) [ "$target" = all ] && target=primary ;;
  -replace=hcloud_server.public*) replace="$(sed -E 's/.*\["(.*)"\].*/\1/' <<<"$a")" ;;
  -replace=hcloud_server.primary) replace=primary ;;
esac; done
wanted() { grep -qx "$1" "$LAB/pending" || [ "$(cat "$LAB/replace")" = "$1" ]; }
case "$cmd" in
  plan) echo "$target" > "$LAB/target"; echo "$replace" > "$LAB/replace" ;;
  show)
    if [ "${*: -1}" != tfplan ]; then
      [ -e "$LAB/state-primary" ] && echo '{"values":{"root_module":{"resources":[{"address":"hcloud_volume.primary","values":{"id":42}}]}}}' || echo '{}'
      exit 0
    fi
    t="$(cat "$LAB/target")"; list=()
    for s in primary ns1 ns2 ns3; do
      [ "$t" = all ] || [ "$t" = "$s" ] || continue
      wanted "$s" || continue
      a='["create"]'; before=null
      if [ -e "$LAB/state-$s" ]; then
        a='["delete","create"]'; p=false; grep -qx "$s" "$LAB/protected" && p=true
        before="{\"id\":7,\"delete_protection\":$p}"
      fi
      n="hcloud_server.public[\\\"$s\\\"]"; [ "$s" = primary ] && n=hcloud_server.primary
      list+=("{\"address\":\"$n\",\"type\":\"hcloud_server\",\"change\":{\"actions\":$a,\"before\":$before}}")
    done
    if { [ "$t" = all ] || [ "$t" = primary ]; } && [ -e "$LAB/state-primary" ] && [ ! -e "$LAB/state-attachment" ]; then
      list+=('{"address":"hcloud_volume_attachment.primary","type":"hcloud_volume_attachment","change":{"actions":["create"]}}')
    fi
    [ -e "$LAB/risky" ] && list+=('{"address":"hcloud_volume.primary","type":"hcloud_volume","change":{"actions":["delete","create"]}}')
    [ -e "$LAB/unplugged" ] && list+=('{"address":"hcloud_server_network.production[0]","type":"hcloud_server_network","change":{"actions":["delete"]}}')
    connected=true; [ -e "$LAB/no-production" ] && connected=false
    (IFS=,; echo "{\"planned_values\":{\"outputs\":{\"production_connected\":{\"value\":$connected}}},\"resource_changes\":[${list[*]:-}]}") ;;
  apply)
    t="$(cat "$LAB/target")"
    if grep -qx "$t" "$LAB/sold-out"; then echo "Error: error during placement (resource_unavailable, 0123)"; exit 1; fi
    if grep -qx "$t" "$LAB/refused"; then echo "Error: something else (invalid_input, 0123)"; exit 1; fi
    for s in primary ns1 ns2 ns3; do
      [ "$t" = "$s" ] || continue
      if wanted "$s"; then echo "apply $s" >> "$LAB/events"; touch "$LAB/state-$s"; sed -i "/^$s\$/d" "$LAB/pending"; echo none > "$LAB/replace"; fi
      if [ "$s" = primary ]; then touch "$LAB/state-attachment"; fi
    done ;;
  import)
    [ -e "$LAB/attached-by-hand" ] || exit 1
    echo "import attachment" >> "$LAB/events"; touch "$LAB/state-attachment" ;;
  state)
    [ -e "$LAB/state-primary" ] && echo "hcloud_server.primary"
    [ -e "$LAB/state-attachment" ] && echo "hcloud_volume_attachment.primary"
    for s in ns1 ns2 ns3; do [ -e "$LAB/state-$s" ] && echo "hcloud_server.public[\"$s\"]"; done; true ;;
  output) echo '{"ns1":{"ipv4":"ns1"},"ns2":{"ipv4":"ns2"},"ns3":{"ipv4":"ns3"}}' ;;
esac
T
cat > "$lab/bin/check" <<'T'
#!/usr/bin/env bash
echo "check $1" >> "$LAB/events"
[ -e "$LAB/state-$1" ] && ! grep -qx "$1" "$LAB/broken"
T
cat > "$lab/bin/stop" <<'T'
#!/usr/bin/env bash
echo "stop" >> "$LAB/events"
T
chmod +x "$lab/bin/"*

roll() { LAB="$lab" PATH="$lab/bin:$PATH" DNS_CHECK="$lab/bin/check" DNS_STOP="$lab/bin/stop" ROLL_STALE_WAIT=0 REBUILD="${rebuild:-none}" "$lab/infra/roll.sh" "$@" > "$lab/out" 2>&1; }
applied() { grep '^apply' "$lab/events" 2>/dev/null | cut -d' ' -f2 | tr '\n' ' ' || true; }
reset() { rebuild=none; rm -f "$lab"/state-* "$lab/risky" "$lab/no-production" "$lab/unplugged" "$lab/attached-by-hand"; : > "$lab/events"; : > "$lab/broken"; : > "$lab/sold-out"; : > "$lab/refused"; : > "$lab/protected"; echo none > "$lab/replace"; printf '%s\n' primary ns1 ns2 ns3 > "$lab/pending"; }
expect() { [ "$1" = "$2" ] || { echo "FAIL: $3: got '$1', wanted '$2'"; cat "$lab/out"; exit 1; }; echo "ok: $3"; }

reset; roll plan; expect "$(applied)" "" "plan changes nothing"
reset; roll apply; expect "$(applied)" "primary ns1 ns2 ns3 " "first build goes in order"
: > "$lab/events"; roll apply; expect "$(applied)" "" "a second run changes nothing"

rebuild=ns1; : > "$lab/events"; echo ns2 > "$lab/broken"
if roll apply; then echo "FAIL: a broken server was ignored"; exit 1; fi
expect "$(applied)" "" "nothing is touched while another server is broken"

reset; echo ns2 > "$lab/broken"
if roll apply; then echo "FAIL: a failed new server was ignored"; exit 1; fi
expect "$(applied)" "primary ns1 ns2 " "a server that fails its check stops the rollout"

reset; roll apply; : > "$lab/events"; rebuild=ns2; roll apply
expect "$(applied)" "ns2 " "a server named in rebuild is rebuilt, and only that one"
expect "$(tr '\n' ',' < "$lab/events" | grep -o 'check ns1,check ns3,apply ns2,check ns2' >/dev/null && echo yes)" yes "the others are checked before it, and it is checked after"

reset; roll apply; printf 'ns1\nns2\nns3\n' > "$lab/pending"; : > "$lab/events"
if roll apply; then echo "FAIL: servers were rebuilt without being asked"; exit 1; fi
expect "$(applied)$(grep -c 'without being asked' "$lab/out")" "1" "a plan that would rebuild a server nobody named is refused"

reset; roll apply; : > "$lab/events"; rebuild=ns1; echo ns1 > "$lab/protected"
if roll apply; then echo "FAIL: a protected server was rebuilt"; exit 1; fi
expect "$(applied)$(grep -c 'delete protection on' "$lab/out")" "1" "a server with delete protection is refused before anything changes"

reset; roll apply; : > "$lab/events"; rebuild=primary; echo primary > "$lab/protected"
if roll apply; then echo "FAIL: a protected primary was rebuilt"; exit 1; fi
expect "$(applied)$(grep -c '^stop' "$lab/events")$([ -e "$lab/state-attachment" ] && echo kept)" "0kept" "a protected primary keeps its volume and is not stopped"

reset; roll apply; : > "$lab/events"; rebuild=primary; roll apply
expect "$(grep -E '^(stop|apply)' "$lab/events" | tr '\n' ',')" "stop,apply primary," "the old primary is shut down before it is rebuilt"

reset; roll apply; rm "$lab/state-attachment"; touch "$lab/attached-by-hand"; : > "$lab/events"; roll apply
expect "$(grep -cx 'import attachment' "$lab/events")$(applied)" "1" "a volume attached again by hand is recorded, not attached twice"

reset; roll apply; rm "$lab/state-attachment"; : > "$lab/events"; roll apply
expect "$([ -e "$lab/state-attachment" ] && echo attached)$(applied)" "attached" "a detached volume is attached again without rebuilding the primary"

reset; rebuild=ns4
if roll plan; then echo "FAIL: an unknown rebuild name was accepted"; exit 1; fi
expect "$(grep -c 'rebuild must be' "$lab/out")" 1 "an unknown rebuild name is refused"

noted() { grep -c 'no production server yet' "$lab/out" || true; }
reset; roll apply; expect "$(noted)" 0 "says nothing when production is connected"
reset; touch "$lab/no-production"; roll plan; expect "$(noted)" 1 "a plan says that production is missing"
roll apply; expect "$(noted) $(applied)" "1 primary ns1 ns2 ns3 " "the servers are built without production, and it is said"

reset; roll apply; : > "$lab/events"; touch "$lab/no-production" "$lab/unplugged"
if roll apply; then echo "FAIL: production was disconnected"; exit 1; fi
expect "$(applied)" "" "a run that would disconnect production is refused"

reset; printf 'ns1\nns2\n' > "$lab/sold-out"
if roll apply; then echo "FAIL: an unfinished build passed"; exit 1; fi
expect "$(applied)$(grep -c 'Not finished: ns1 ns2 ' "$lab/out")" "primary ns3 1" "sold-out servers are left for later and the run says so"
: > "$lab/sold-out"; : > "$lab/events"; roll apply; expect "$(applied)" "ns1 ns2 " "a later run adds the missing servers"

reset; roll apply; rebuild=ns1; echo ns1 > "$lab/sold-out"; : > "$lab/events"
if roll apply; then echo "FAIL: a lost server was ignored"; exit 1; fi
expect "$(applied)" "" "a server that cannot be replaced stops the rollout"

reset; echo primary > "$lab/sold-out"
if roll apply; then echo "FAIL: a missing primary was ignored"; exit 1; fi
expect "$(applied)" "" "nothing is built without the primary"

reset; echo ns1 > "$lab/refused"
if roll apply; then echo "FAIL: another error was ignored"; exit 1; fi
expect "$(applied)" "primary " "any other error still stops the rollout"

reset; touch "$lab/risky"
if roll apply; then echo "FAIL: a plan deleting the data volume was applied"; exit 1; fi
expect "$(applied)" "" "a plan that deletes the data volume is refused"
