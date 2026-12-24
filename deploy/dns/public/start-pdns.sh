#!/bin/sh
# Starts PowerDNS on a public server: writes the settings that differ per
# server and prepares the zone database, keeping the copies already in it.
set -eu
umask 077
cat > /run/pdns.d/local.conf <<CONF
local-address=127.0.0.1,$PRIVATE_IP
allow-notify-from=$PRIMARY_IP/32
# How often to ask the primary for changes, in case a notice was lost.
xfr-cycle-interval=$XFR_EVERY
CONF
python3 /opt/dns/prepare-db.py
unset TSIG_SECRET
exec pdns_server --guardian=no --daemon=no --disable-syslog --write-pid=no
