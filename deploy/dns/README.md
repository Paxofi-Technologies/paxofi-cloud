# What runs on the DNS servers

| Folder | Runs on | What |
|---|---|---|
| `primary/` | the hidden primary | MySQL, PowerDNS with its API on loopback, a TLS proxy for the API, and the canary that writes the time into `dns-canary.paxoficloud.com` every minute |
| `public/` | `ns1`, `ns2`, `ns3` | PowerDNS with its own copy of every zone, `dnsdist` in front of it |
| `host/` | all four | firewall rules, start-up (`up.sh`), the primary's nightly backup |
| `check.sh` | anywhere | checks one public server from outside |
| `test/run.sh` | CI, or a Linux machine with Docker | builds all four in network namespaces and tests the threat model, including stopping each server |

The servers are created and changed by `infra/dns/` (its README has the steps).
Zones reach the public servers through a catalog zone, so both new **and
deleted** zones follow without any change on the servers.
