#!/bin/sh
# Runs before Nginx starts (the image's /docker-entrypoint.d). cloudflared runs
# on the host, so its requests reach this container from one address: the
# gateway of the container's own network. Only that address and loopback may name
# the visitor in CF-Connecting-IP (identity threat model T-46, self-test ST-03);
# another container on the network may not. Without a gateway Nginx does not start.
set -eu
gateway="$(ip -4 route show default | awk '$2 == "via" { print $3; exit }')"
if ! printf '%s' "$gateway" | grep -Eq '^([0-9]{1,3}\.){3}[0-9]{1,3}$'; then
  echo "trusted-proxy: no default gateway found" >&2
  exit 1
fi
printf 'set_real_ip_from 127.0.0.1;\nset_real_ip_from %s;\n' "$gateway" > /var/run/trusted-proxy.conf
