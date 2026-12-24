#!/bin/sh
# Starts PowerDNS on the hidden primary: writes the settings that differ per
# server, then makes sure the transfer key and the catalog zone exist.
set -eu
umask 077
also=""
for ip in $PUBLIC_SERVERS; do also="$also${also:+,}$ip:5300"; done
cat > /run/pdns.d/local.conf <<CONF
local-address=127.0.0.1,$PRIVATE_IP
also-notify=$also
# How often to look for changed zones to announce, in seconds.
xfr-cycle-interval=$XFR_EVERY
gmysql-password=$DB_PASSWORD
api-key=$API_KEY
CONF

catalog=catalog.paxoficloud.internal
pdnsutil import-tsig-key transfer hmac-sha256 "$TSIG_SECRET" >/dev/null
if ! pdnsutil list-all-zones 2>/dev/null | grep -qx "$catalog"; then
  pdnsutil create-zone "$catalog" >/dev/null
fi
pdnsutil set-kind "$catalog" producer >/dev/null
pdnsutil set-meta "$catalog" TSIG-ALLOW-AXFR transfer >/dev/null
unset API_KEY TSIG_SECRET DB_PASSWORD
exec pdns_server --guardian=no --daemon=no --disable-syslog --write-pid=no
