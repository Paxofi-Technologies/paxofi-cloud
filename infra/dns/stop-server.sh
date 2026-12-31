#!/usr/bin/env bash
# Shuts one server down cleanly through the Hetzner API and waits until it is
# off (at most five minutes). roll.sh runs it before a rebuild of the hidden
# primary, because OpenTofu detaches the primary's volume before it deletes the
# server. Prints no IDs or addresses: the log is public.
#   stop-server.sh <server id>    (token in TF_VAR_hcloud_token)
set -euo pipefail
id="${1:?usage: stop-server.sh <server id>}"
[[ "$id" =~ ^[0-9]+$ ]] || { echo "stop-server.sh: not a server ID" >&2; exit 64; }
: "${TF_VAR_hcloud_token:?the Hetzner token is not set}"
api="https://api.hetzner.cloud/v1/servers/$id"
# The token goes in on standard input, never on the command line.
call() { printf 'Authorization: Bearer %s\n' "$TF_VAR_hcloud_token" | curl -sSf --max-time 30 -H @- "$@"; }
status() { call "$api" | jq -r '.server.status'; }

[ "$(status)" = off ] && { echo "  the old server is already off"; exit 0; }
call -X POST "$api/actions/shutdown" > /dev/null
for _ in $(seq 60); do
  sleep 5
  [ "$(status)" = off ] && { echo "  the old server shut down cleanly"; exit 0; }
done
echo "stop-server.sh: the server is still running after five minutes" >&2
exit 1
