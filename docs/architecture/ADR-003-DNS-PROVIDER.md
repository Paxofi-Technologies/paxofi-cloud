# ADR-003: DNS for customer zones, self-hosted on our own servers

- **Status:** Accepted. CEO decision, 14 Dec 2026: no AWS or any other third-party DNS service; we run our own on our VPS or dedicated servers.
- **History:** the first version, merged earlier on 14 Dec 2026 in #242, chose Amazon Route 53. The CEO rejected that the same day, and this version replaces it.
- **Scope:** Customer DNS zones and records (SRS DOM-006…013, Sprint 5), hosting records (Sprint 6) and default name servers for new registrations (provisioning PV-18, R-20).
- **Date:** 2026-12-14
- **Amended:** 2026-12-14 (CEO decision): rule 1 now places `ns3` with a different provider from Hetzner; rule 12 adds one-server-at-a-time changes; new rule 14 records when to reconsider extra outside capacity.
- **Amended:** 2026-12-20 (CEO decisions): ConnectReseller is dropped as a registrar (its prices are too high); failover is between the registrars we already use. Until launch, all three public name servers run on Hetzner, in different locations; after launch `ns3` moves to a different provider (rule 1).
- **Amended:** 2026-12-24 (built; design approved by the CEO): rule 2 uses a catalog zone instead of autosecondaries, which never remove a deleted zone; rule 1 says where the primary runs; rules 12 and 13 name the files.
- **Proposed amendment:** 2026-12-29 (direction approved by the CEO, design under review): after launch, `ns3` moves to Bunny DNS as an always-on second provider, instead of a server of ours at another company (rules 1 and 2). Our own servers remain the source, and rule 14's review is brought forward by the CEO. The design, and what must be proved first, is in `docs/security/THREAT-MODEL-DNS-SERVERS.md` section 7. Until it is approved and built, the rules below stand.

## Context

Today a new domain gets whatever name servers its registrar applies, because `DOMAIN_DEFAULT_NAMESERVERS` is empty (PV-18). We register through five registrars: DomainNameAPI, go54, Namecheap, Dynadot and Spaceship. ConnectReseller was planned as a sixth registrar but was dropped by CEO decision on 20 Dec 2026 because its prices are too high; failover is between the five registrars above. If customer DNS lived at each registrar, we would need:

- five different record APIs;
- a DNS move whenever a domain is transferred or a new registration fails over to another registrar;
- different name servers for each customer, depending on which registrar won the price comparison.

Sprint 5 adds DNS zones and records for customers. Sprint 6 (hosting) needs to write A, MX and TXT records for cPanel accounts.

What we need:

1. **Our own authoritative DNS**, independent of the registrar, behind an application contract like every other provider.
2. **Fixed, PaxofiCloud-branded name servers** (`ns1`–`ns3.paxoficloud.com`) that are the same for every customer, so the servers behind them can change without touching any domain at the registry.
3. **No third-party DNS service** (CEO decision): the name servers run on servers we control.
4. An API for the application, DNSSEC signing available when we turn it on, and no single server whose loss takes every customer domain offline.

## Options assessed

| Option | Notes |
|---|---|
| Each registrar's own DNS | Name servers differ per registrar; DNS breaks or must be copied on transfer and failover. Rejected. |
| Managed DNS service (Route 53, Cloudflare, Hetzner DNS and others) | Rejected by the CEO: no third-party DNS. |
| BIND 9 with dynamic updates | Mature, but zone files and `nsupdate` are a poor fit for an application API, and adding a zone needs configuration changes on every server |
| cPanel / WHM DNS cluster | Tied to hosting servers and their licences, and not meant for domains without hosting. Rejected. |
| **PowerDNS Authoritative Server** with a MySQL backend | **Chosen.** Built-in HTTP API for zones and records; live DNSSEC signing built in; primary and secondary through standard zone transfers, with new zones created on secondaries automatically; open source (GPL), widely used by hosting companies and registries; runs well on a small VPS. |

## Decision

Run **PowerDNS Authoritative Server** on our own servers, published as **`ns1.paxoficloud.com`, `ns2.paxoficloud.com` and `ns3.paxoficloud.com`**.

**Topology**

1. **One primary, two public secondaries.** The primary holds the MySQL backend and the HTTP API, and is reachable only on the private network, never from the internet. It is a server of its own, separate from the production server. Three public servers answer queries:
   - `ns1`, on a VPS in one Hetzner location;
   - `ns2`, on a VPS in a **different** location, for example Falkenstein and Helsinki;
   - `ns3`, with a **different provider from Hetzner** (a dedicated server or VPS at another company, on another network).

   **Staged by CEO decision (20 Dec 2026):** until launch, `ns3` also runs on Hetzner, in a third location different from `ns1` and `ns2`, and reaches the primary over Hetzner's private network like the others. After launch it moves to another provider and data centre: a new server is built from `deploy/dns/`, its host record is changed, and the old one is removed once the new one answers with the current serial. Until then a Hetzner-wide outage can take all three offline (recorded as a residual risk below).

   Once `ns3` has moved, losing any one server, one data centre, or Hetzner as a whole still leaves at least one name server answering. A single Hetzner network incident can therefore not take every customer domain offline. The primary may stay at Hetzner, because the public servers keep answering from their own copies while it is down. Only changes wait until it is back.
2. **Zone transfers.** Secondaries receive zones by NOTIFY with AXFR/IXFR, signed with TSIG keys. `ns3`, outside Hetzner's private network, reaches the primary over a WireGuard tunnel, so the primary is still never exposed to the internet. The primary publishes the list of its zones as a *catalog zone* (RFC 9432), which the public servers follow. A zone created on the primary appears on all three public servers, and a deleted one disappears from them, without any configuration change. (Autosecondaries, the first choice, were rejected when tested on 24 Dec 2026: they only ever add zones, so a departed customer's zone would have kept answering, against rule 9.)
3. **Rate limiting and abuse.** `dnsdist` in front of each public server applies per-source rate limits, refuses `ANY` queries and drops malformed packets. The servers are authoritative only: recursion is off everywhere, so they cannot be used as open resolvers. Firewalls allow 53/udp and 53/tcp from the internet, and nothing else except SSH from staff IPs and the private network.
4. **Branded name-server hosts.** `ns1`–`ns3.paxoficloud.com` are registered as child name servers (host objects with glue) at the registrar for `paxoficloud.com`, using each server's IPv4 and IPv6 address. The matching A and AAAA records go in the `paxoficloud.com` zone. Changing a server later only changes these host records.

**Application rules**

5. **Contract first.** A `DnsZones` contract in `src/Application/Contracts` covers creating a zone, listing records, changing records and deleting a zone. The PowerDNS adapter is in `src/Integration/Dns/PowerDns` and calls the primary's HTTP API through `ProviderHttpClient` over the private network. No application code sees PowerDNS types.
6. **Credential.** The PowerDNS API key is stored like every other provider credential: encrypted, entered in admin → API providers, and handled under the provider-connections threat model. It is never in the repository, the deploy files or chat. The API listens only on the private network and accepts only the provider worker's private address.
7. **Default name servers.** `DOMAIN_DEFAULT_NAMESERVERS` becomes `ns1…ns3.paxoficloud.com` in production. The registration job creates the zone **before** the register call, so the domain resolves from its first minute. This also closes provisioning R-20 for Spaceship once its separate name-server call runs.
8. **Custom name servers stay allowed.** A customer who sets their own name servers keeps the zone, which we never delete while the domain is with us. The portal shows that our records are not live.
9. **No dangling zones.** A zone is deleted only after the domain has left us (expired past redemption, or transferred out) **and** its name servers no longer point at ours.
10. **Writes are guarded.** Record changes are written only in production. Staging uses a simulated DNS provider, the same pattern as the simulated registrar, and every change is audited. CI runs the adapter's integration tests against a PowerDNS container.
11. **DNSSEC** is off at launch. It is turned on per zone in a later change with its own threat-model section: PowerDNS live signing, DS record at the registrar, and key rollover.

**Operations**

12. **Built as code.** The DNS servers are built from `infra/dns/` (OpenTofu and cloud-init) and `deploy/dns/` (what runs on them), with no hand-built servers. Server and dnsdist versions are pinned and updated through Dependabot or a monthly patch window. **One server at a time:** every change to the servers (software update, configuration, firewall) is applied to one public name server first. It is checked for authoritative answers and the current serial, and only then rolled out to the next. A bad change can therefore never break all three at once.
13. **Monitoring.** The service status page (SS) queries each public name server for a canary record every minute, and staff are emailed when one stops answering or serves a stale serial. The primary's MySQL is backed up nightly with the platform backups. Each secondary also holds a full copy of every zone.
14. **When to reconsider outside capacity.** Our servers stay the only DNS service by CEO decision. This decision is reviewed with the CEO, and not changed by engineering alone, when either of these happens first:
    - an attack or outage takes down two or more public name servers at once;
    - we reach about **10,000 customer zones**.

    The option to decide then is a managed secondary that copies our zones by the same zone transfers. Because customers only see `ns1`–`ns3.paxoficloud.com`, it could be added without any customer changing anything.

## Consequences

- **No outside DNS vendor:** no new supplier, contract or per-zone fee. The cost is three small servers.
- **Portability:** customers only ever see `ns1`–`ns3.paxoficloud.com`. Registrar failover (between the registrars we already use) and transfers never change a customer's DNS, and the servers can be moved by updating three host records.
- **We own the uptime:** an outage of our DNS takes customer websites and email offline. That is why three public servers in at least two locations is a minimum, not an option. A large DDoS against the name servers is the main residual risk. It is reduced by the provider's network DDoS filtering, dnsdist rate limits and separate locations. Placing `ns3` with a different provider from Hetzner removes the single-provider outage risk; until it moves after launch, a Hetzner-wide outage would take all three offline. If attacks or growth outgrow three servers, rule 14 sets when to review adding capacity.
- **CEO inputs (no AWS):**
  - three servers: for now, three small VPS in three different Hetzner locations (or permission to create them in the Hetzner project); after launch, `ns3` on a dedicated server or VPS at **another provider**;
  - registration of the child name servers `ns1`–`ns3.paxoficloud.com` at the registrar for `paxoficloud.com`, once their IP addresses exist.
- **Hosting (Sprint 6):** cPanel accounts use our zone for their A, MX and TXT records. WHM's own DNS is not authoritative for customer domains.
- **VPS (Sprint 7):** reverse DNS (PTR) stays with the IP owner (Hetzner).
- **Threat model:** before code, the Sprint 5 domain-management threat model adds the DNS section: record validation, per-account limits, audit, zone lifecycle, zone takeover, API exposure, TSIG and DDoS.
- **Exit:** because DNS sits behind `DnsZones`, the backend can change without changing the application layer.
