#!/usr/bin/env bash
# Applies infra/dns one server at a time (ADR-003 rule 12; NS-9, NS-10).
#   roll.sh plan    shows what would change; changes nothing
#   roll.sh apply   network, addresses and the hidden primary first, then ns1,
#                   ns2 and ns3 in turn. A server is touched only while every
#                   other existing public server passes the outside check, and
#                   the next one only after this one passes it. A new server
#                   whose location is sold out is left for a later run.
# An existing server is rebuilt only when REBUILD names it (primary, ns1, ns2
# or ns3): a rebuild deletes it first, and its location may have none left.
# Run by the workflow after `tofu init`. Its output goes to a PUBLIC log:
# resource names, actions and results only.
set -euo pipefail
cd "$(dirname "$0")"
mode="${1:?usage: roll.sh plan|apply}"
case "$mode" in plan|apply) ;; *) echo "usage: roll.sh plan|apply" >&2; exit 64 ;; esac
CHECK="${DNS_CHECK:-../../deploy/dns/check.sh}"
STOP="${DNS_STOP:-./stop-server.sh}"
rebuild="${REBUILD:-none}"
case "$rebuild" in none|primary|ns1|ns2|ns3) ;; *) echo "::error::rebuild must be none, primary, ns1, ns2 or ns3" >&2; exit 64 ;; esac
logs="$(mktemp -d)"
trap 'rm -rf "$logs" tfplan' EXIT
servers=(ns1 ns2 ns3)

run_tofu() { # run_tofu <what> <arguments>; 75 when $may_be_sold_out is yes and Hetzner has no server left
  local what="$1"; shift
  if ! tofu "$@" -no-color > "$logs/tofu.log" 2>&1; then
    if [ "${may_be_sold_out:-no}" = yes ] && grep -q '(resource_unavailable' "$logs/tofu.log"; then return 75; fi
    echo "::error::$what failed. Redacted summary (IDs, IPs, hosts and URLs removed):"
    ./error-summary.sh "$logs/tofu.log"
    exit 1
  fi
}

# make_plan <arguments>: writes tfplan, lists its changes and refuses a plan
# that deletes anything but a server or a certificate being replaced. A server
# is replaced only when REBUILD names it, and never while Hetzner's delete
# protection is on for it: OpenTofu would detach the primary's volume first
# and only then be refused, leaving the primary without its data.
changes=""
make_plan() {
  local risky unasked protected
  run_tofu "tofu plan" plan -out=tfplan -lock-timeout=5m "$@"
  tofu show -json tfplan > "$logs/plan.json"
  changes="$(jq -r '.resource_changes[]? | select(.change.actions | (. != ["no-op"] and . != ["read"])) | "\(.change.actions | join("+"))\t\(.address)"' "$logs/plan.json" | sort)"
  [ -z "$changes" ] || printf '%s\n' "$changes" | sed 's/^/  /'
  risky="$(jq -r '.resource_changes[]? | select(.change.actions | index("delete")) | select((.change.actions | index("create") | not) or (.type | IN("hcloud_server", "hcloud_volume_attachment", "tls_locally_signed_cert", "tls_cert_request") | not)) | .address' "$logs/plan.json")"
  if [ -n "$risky" ]; then
    echo "::error::This plan would delete: $(tr '\n' ' ' <<<"$risky"). Not applied automatically."
    exit 1
  fi
  unasked="$(jq -r --arg rebuild "$rebuild" '.resource_changes[]? | select(.type == "hcloud_server" and (.change.actions | index("delete"))) | (.address | if . == "hcloud_server.primary" then "primary" else capture("\\[\"(?<n>[^\"]+)\"\\]").n end) | select(. != $rebuild)' "$logs/plan.json")"
  if [ -n "$unasked" ]; then
    echo "::error::This plan would rebuild $(tr '\n' ' ' <<<"$unasked")without being asked. Nothing was changed. To rebuild a server on purpose, run apply with rebuild set to its name; its location must have servers for sale."
    exit 1
  fi
  protected="$(jq -r '.resource_changes[]? | select(.type == "hcloud_server" and (.change.actions | index("delete")) and (.change.before.delete_protection == true)) | .address' "$logs/plan.json")"
  if [ -n "$protected" ]; then
    echo "::error::$(tr '\n' ' ' <<<"$protected")has delete protection on in Hetzner, so it cannot be rebuilt. Nothing was changed. Turn the protection off in the Hetzner Console only if you mean to rebuild it, then run apply again."
    exit 1
  fi
}

# The ID of a server the last plan replaces, from its state before the plan.
replaced_id() { jq -r --arg a "$1" '.resource_changes[]? | select(.address == $a and (.change.actions | index("delete"))) | .change.before.id // empty' "$logs/plan.json"; }

# Says so when the DNS servers run without production (last full plan).
production_note() {
  if [ "$(jq -r '.planned_values.outputs.production_connected.value' "$logs/plan.json")" = false ]; then
    echo "::notice::There is no production server yet, so nothing can change DNS. After it is built, run this workflow with apply once more to connect it."
  fi
}

in_state() { tofu state list 2>/dev/null | grep -qxF "$1"; }
address_of() { tofu output -json name_servers 2>/dev/null | jq -r --arg ns "$1" '.[$ns].ipv4 // empty'; }
exists() { in_state "hcloud_server.public[\"$1\"]"; }
healthy() { # healthy <server> <seconds to wait>
  local address
  address="$(address_of "$1")"
  [ -n "$address" ] || { echo "::error::$1 has no address"; return 1; }
  "$CHECK" "$address" "$2"
}
others_healthy() {
  local other
  for other in "${servers[@]}"; do
    [ "$other" != "$1" ] && exists "$other" || continue
    healthy "$other" 120 || {
      echo "::error::$other is not healthy, so $1 is not touched. Stopped."
      if [ "$1" = primary ]; then echo "::notice::If every name server serves old data, the hidden primary has stopped: see \"When the name servers serve old data\" in infra/dns/README.md."; fi
      exit 1
    }
  done
}

# replace_for <server>: sets $replace to -replace for that server when REBUILD
# names it and it exists, otherwise to nothing.
replace=()
replace_for() {
  replace=()
  [ "$rebuild" = "$1" ] || return 0
  if [ "$1" = primary ]; then
    if in_state hcloud_server.primary; then replace=("-replace=hcloud_server.primary"); fi
  elif exists "$1"; then replace=("-replace=hcloud_server.public[\"$1\"]"); fi
}

if [ "$mode" = plan ]; then
  echo "Planned changes:"
  replace_for "$rebuild"
  make_plan ${replace[@]+"${replace[@]}"}
  [ -n "$changes" ] || echo "  none"
  production_note
  exit 0
fi

echo "1. Network, addresses, firewalls and the hidden primary"
others_healthy primary
# The data volume may have been attached again by hand (Hetzner Console) after
# a run stopped half way. Record that attachment instead of attaching twice.
if in_state hcloud_server.primary && ! in_state hcloud_volume_attachment.primary; then
  volume_id="$(tofu show -json 2>/dev/null | jq -r '.values.root_module.resources[]? | select(.address == "hcloud_volume.primary") | .values.id // empty')"
  if [ -n "$volume_id" ] && tofu import -lock-timeout=5m -no-color hcloud_volume_attachment.primary "$volume_id" > "$logs/import.log" 2>&1; then
    echo "  the data volume is attached already: recorded"
  else
    echo "  the data volume is not attached: it will be attached"
  fi
fi
targets=(hcloud_server_network.production hcloud_volume_attachment.primary hcloud_server.primary
  hcloud_primary_ip.ipv4 hcloud_primary_ip.ipv6 hcloud_firewall.public cloudflare_dns_record.api)
replace_for primary
make_plan "${targets[@]/#/-target=}" ${replace[@]+"${replace[@]}"}
if [ -n "$changes" ]; then
  # OpenTofu detaches the volume before it deletes the old primary, so stop
  # the old primary first: MySQL must not lose its disk while running.
  old_primary="$(replaced_id hcloud_server.primary)"
  if [ -n "$old_primary" ]; then "$STOP" "$old_primary" || { echo "::error::The old primary did not shut down. Nothing was changed."; exit 1; }; fi
  run_tofu "tofu apply" apply -lock-timeout=5m tfplan
  # A replaced primary must be feeding the existing public servers again.
  # Give their copies time to go stale first, or a dead primary would pass.
  if grep -q 'hcloud_server.primary$' <<<"$changes" && exists ns1; then sleep "${ROLL_STALE_WAIT:-330}"; fi
  others_healthy primary
else
  echo "  no change"
fi

step=2
sold_out=()
for server in "${servers[@]}"; do
  echo "$step. $server"; step=$((step + 1))
  replace_for "$server"
  make_plan "-target=hcloud_server.public[\"$server\"]" ${replace[@]+"${replace[@]}"}
  if [ -z "$changes" ]; then echo "  no change"; continue; fi
  if extra="$(cut -f2 <<<"$changes" | grep -vxF "hcloud_server.public[\"$server\"]")"; then
    echo "::error::Rolling $server would also change: $(tr '\n' ' ' <<<"$extra"). Stopped."
    exit 1
  fi
  others_healthy "$server"
  # Only a server that does not exist yet can wait: a replaced one is already gone.
  may_be_sold_out=no; exists "$server" || may_be_sold_out=yes
  if run_tofu "tofu apply" apply -lock-timeout=5m tfplan; then :; else
    [ $? = 75 ] || exit 1
    echo "::warning::$server: Hetzner has none of this server type left in its location. Going on without it."
    sold_out+=("$server"); continue
  fi
  healthy "$server" 900 || { echo "::error::$server does not pass the check. Stopped before the next server."; exit 1; }
done

may_be_sold_out=no
if [ "${#sold_out[@]}" -gt 0 ]; then
  echo "::error::Not finished: ${sold_out[*]} could not be created because Hetzner is sold out there. Everything else is in place. Run apply again when it is back in stock."
  exit 1
fi

echo "$step. Everything matches the code"
make_plan
if grep -q 'hcloud_server\.' <<<"$changes"; then
  echo "::error::A server still differs from the code. Stopped."
  exit 1
fi
run_tofu "tofu apply" apply -lock-timeout=5m tfplan
for server in "${servers[@]}"; do healthy "$server" 120 || { echo "::error::$server is not healthy after the rollout."; exit 1; }; done
production_note
echo "Done: ns1, ns2 and ns3 are answering with current data."
