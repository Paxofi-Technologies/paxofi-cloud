#!/usr/bin/env bash
# Checks one public name server from outside (NS-9): it answers for the test
# zone with authority, its data is fresh, and it refuses what it must refuse.
# Waits for a new server to fill itself.
#   check.sh <address> [seconds to wait] [oldest canary age in seconds]
set -uo pipefail
server="${1:?usage: check.sh <address> [wait seconds] [max age seconds]}"
wait="${2:-600}"
max_age="${3:-300}"
zone=dns-canary.paxoficloud.com
ask() { dig "@$server" +time=3 +tries=1 +norecurse "$@" 2>/dev/null; }

problem=""
once() {
  local soa stamp age
  soa="$(ask "$zone" SOA)"
  grep -q 'status: NOERROR' <<<"$soa" || { problem="does not answer for the test zone"; return 1; }
  grep -Eq '^;; flags:[a-z ]* aa[ ;]' <<<"$soa" || { problem="answers without authority"; return 1; }
  ask +tcp "$zone" SOA | grep -q 'status: NOERROR' || { problem="does not answer over TCP"; return 1; }
  stamp="$(ask +short "time.$zone" TXT | tr -d '"')"
  [[ "$stamp" =~ ^[0-9]{1,12}$ ]] || { problem="has no canary time"; return 1; }
  age=$(( $(date +%s) - stamp ))
  [ "$age" -le "$max_age" ] || { problem="serves old data ($age seconds old)"; return 1; }
  ask "$zone" ANY | grep -q 'status: REFUSED' || { problem="does not refuse ANY"; return 1; }
  dig "@$server" +time=3 +tries=1 +recurse example.com A 2>/dev/null | grep -q 'status: REFUSED' || { problem="does not refuse other people's names"; return 1; }
  ask +tcp "$zone" AXFR | grep -q "SOA" && { problem="lets anyone copy a zone"; return 1; }
  return 0
}

deadline=$(( $(date +%s) + wait ))
until once; do
  if [ "$(date +%s)" -ge "$deadline" ]; then echo "FAILED: $problem" >&2; exit 1; fi
  sleep 5
done
echo "OK"
