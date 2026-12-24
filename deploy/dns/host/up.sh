#!/usr/bin/env bash
# Brings a DNS server up from /opt/paxofi-dns (written by cloud-init): the
# firewall first, then the primary's data volume, then the containers. Safe to
# repeat. Two systemd units run it at every boot:
#   up.sh prepare   before Docker, which restarts the containers on its own: the
#                   firewall and the volume must be there first
#   up.sh           after Docker: starts the containers
set -euo pipefail
umask 077
BASE="${PAXOFI_DNS_BASE:-/opt/paxofi-dns}"
ENV_FILE="$BASE/dns.env"

setting() { sed -n "s/^$1=//p" "$ENV_FILE" | head -n 1; }
role="$(setting ROLE)"
case "$role" in primary|public) ;; *) echo "dns.env: ROLE must be primary or public" >&2; exit 1 ;; esac

# Prints the firewall rules for this server. Values are format-checked, so a
# setting can never add a rule.
firewall_rules() {
  local file name value
  file="$(cat "$BASE/host/nftables-common.nft" "$BASE/host/nftables-$role.nft")"
  for name in PRIVATE_IP APP_PRIVATE_IP PRIMARY_IP PUBLIC_IPV4 PUBLIC_IPV6 PUBLIC_SERVERS; do
    case "$file" in *"@$name@"*) ;; *) continue ;; esac
    value="$(setting "$name")"
    [[ "$value" =~ ^[0-9a-f.:\ ]{3,200}$ ]] || { echo "dns.env: $name is missing or malformed" >&2; return 1; }
    [ "$name" = PUBLIC_SERVERS ] && value="${value// /, }"
    file="${file//@$name@/$value}"
  done
  printf '%s\n' "$file"
}

if [ "${1:-}" = firewall-rules ]; then firewall_rules; exit; fi

prepare() {
  local rules data device
  rules="$(firewall_rules)"
  nft -f - <<<"$rules"
  [ "$role" = primary ] || return 0
  data="$(setting DATA_DIR)"
  device="$(setting VOLUME_DEVICE)"
  # The volume is attached just after the server is created.
  for _ in $(seq 1 60); do [ -b "$device" ] && break; sleep 5; done
  [ -b "$device" ] || { echo "the data volume did not appear" >&2; return 1; }
  mkdir -p "$data"
  # Never formats: the volume is created with a filesystem.
  mountpoint -q "$data" || mount -o noatime,nodev,nosuid,noexec "$device" "$data"
  install -d -m 0700 -o 999 -g 999 "$data/mysql"
  install -d -m 0755 "$data/state"
  # The TLS proxy runs as user 101.
  chown -R 101:101 "$(setting TLS_DIR)"
  chmod 0500 "$(setting TLS_DIR)"
}
prepare
if [ "${1:-}" = prepare ]; then exit; fi

# The containers listen on the private address: wait until it is configured.
private_ip="$(setting PRIVATE_IP)"
for _ in $(seq 1 60); do ip -o addr show | grep -qF " $private_ip/" && break; sleep 2; done

cd "$BASE/$role"
exec docker compose --env-file "$ENV_FILE" up -d --remove-orphans --wait --wait-timeout 300
