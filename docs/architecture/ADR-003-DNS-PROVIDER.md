# ADR-003: DNS provider for customer zones

- **Status:** Accepted. The CEO approved it in advance on 14 Dec 2026 and asked for Claude's recommendation.
- **Scope:** Customer DNS zones and records (SRS DOM-006…013, Sprint 5), hosting records (Sprint 6) and default name servers for new registrations (provisioning PV-18, R-20).
- **Date:** 2026-12-14

## Context

Today a new domain gets whatever name servers its registrar applies, because `DOMAIN_DEFAULT_NAMESERVERS` is empty (PV-18). We register through five registrars: DomainNameAPI, go54, Namecheap, Dynadot and Spaceship. ConnectReseller joins in Sprint 5 for failover. If customer DNS lived at each registrar, we would need:

- five or six different record APIs, each with different limits and record types;
- a DNS move whenever a domain is transferred or a new registration fails over to another registrar;
- different name servers for each customer, depending on which registrar won the price comparison.

Sprint 5 adds DNS zones and records for customers. Sprint 6 (hosting) needs to write A, MX and TXT records for cPanel accounts. The roadmap left the DNS provider as a Sprint 0 placeholder.

What we need:

1. **One authoritative DNS service of our own**, independent of the registrar, behind an application contract like every other provider.
2. **Fixed, PaxofiCloud-branded name servers** (`ns1`–`ns4.paxoficloud.com`) that are the same for every customer. Then we can change DNS providers later by moving the four host names, without updating name servers at the registry for every domain.
3. A complete API, anycast, a strong availability record, and DNSSEC signing available when we turn it on.
4. A cost per zone that is small next to a domain's margin.

## Options assessed (14 Dec 2026)

| Option | Branded fixed name servers | DNSSEC signing | API | Notes |
|---|---|---|---|---|
| Each registrar's own DNS | No (differs per registrar) | Varies | Six different APIs | DNS breaks or must be copied on transfer and on failover; rejected |
| Cloudflare DNS | Only on Business (account custom name servers, through Support) or Enterprise | Yes | Very good | Free zones would show Cloudflare's own name servers, which change between accounts. The branded option needs a paid plan for each zone or account. |
| Hetzner DNS (Hetzner Console) | No (fixed Hetzner host names) | Not documented: the docs mention DS records only | Moving to the Cloud API in 2026 | Free and the same vendor as staging and customer VPS. That is a concentration risk, and there is no branding or confirmed signing. |
| Self-hosted (PowerDNS on our servers) | Yes | Yes | Our own | We would run global anycast DNS ourselves: too much operational risk for this team |
| **Amazon Route 53** with a reusable delegation set | **Yes** (white-label name servers on a reusable delegation set) | Yes (per hosted zone, key in AWS KMS) | Very good; the delegation set is API-only | Paid per hosted zone, with a lower rate after the first 25 zones, plus per-query charges; check the current AWS pricing page before go-live |

## Decision

Use **Amazon Route 53** for every customer zone, all created on **one reusable delegation set**. That set is published as white-label name servers **`ns1.paxoficloud.com` to `ns4.paxoficloud.com`**.

Rules:

1. **Contract first.** A `DnsZones` contract in `src/Application/Contracts` covers creating a zone, listing records, changing records and deleting a zone. The Route 53 adapter is in `src/Integration/Dns/Route53`. No application code sees AWS types. Calls go through `ProviderHttpClient`, with SigV4 signing done by the adapter and no AWS SDK, to keep the dependency rule and SSRF protection.
2. **One delegation set, created once.** Every zone is created with the same `DelegationSetId`. Route 53 cannot attach a delegation set to an existing zone, so a zone created without it is a bug and the adapter refuses to do it.
3. **Branded name-server hosts.** `ns1`–`ns4.paxoficloud.com` are registered as child name servers (host objects with glue) at the registrar for `paxoficloud.com`, using the delegation set's IPv4 and IPv6 addresses. The same A and AAAA records go in the `paxoficloud.com` zone, which stays on Cloudflare.
4. **Default name servers.** `DOMAIN_DEFAULT_NAMESERVERS` becomes `ns1…ns4.paxoficloud.com` in production. The registration job creates the zone **before** the register call, so the domain resolves from its first minute. This also closes provisioning R-20 for Spaceship once its separate name-server call runs.
5. **Custom name servers stay allowed.** A customer who sets their own name servers keeps the zone, which we never delete while the domain is with us. The portal shows that our records are not live.
6. **No dangling zones.** A zone is deleted only after the domain has left us (expired past redemption, or transferred out) **and** its name servers no longer point at ours. This prevents zone takeover.
7. **Least privilege.** A dedicated IAM identity can only manage hosted zones and record sets and read the delegation set. It cannot use IAM, billing or other services. It is stored like every other provider credential (encrypted, admin → API providers, provider-connections threat model), never in the repository or chat.
8. **Writes are guarded like registrar writes.** Record changes are written only in production. Staging uses a simulated DNS provider, the same pattern as the simulated registrar, and every change is audited.
9. **DNSSEC** is off at launch. It is turned on per zone in a later change with its own threat-model section: KMS key, DS record at the registrar, and key rotation.

## Consequences

- **Portability:** customers only ever see `ns1`–`ns4.paxoficloud.com`. Moving to another provider later means copying zones and re-pointing four host names, not touching every domain at the registry. Registrar failover (ConnectReseller) and transfers never change a customer's DNS.
- **Cost:** a small monthly charge per hosted zone, plus queries. It is billed in USD to the company AWS account and should be tracked like the other provider costs. Check the current AWS pricing page before go-live.
- **New vendor:** this adds an AWS account to the supplier list, so the CEO must provide:
  - an AWS account owned by Paxofi, with MFA on the root user and a billing alarm;
  - the restricted IAM credential, entered in admin;
  - registration of the four child name servers at the registrar for `paxoficloud.com`, once the adapter has created the delegation set.
- **Hosting (Sprint 6):** cPanel accounts use our zone for their A, MX and TXT records. WHM's own DNS is not authoritative for customer domains.
- **VPS (Sprint 7):** reverse DNS (PTR) stays at Hetzner, because it belongs to the IP owner.
- **Threat model:** the Sprint 5 domain-management threat model adds the DNS section (record validation, per-account limits, audit, zone lifecycle, zone takeover) before code.
- **Exit:** because the provider sits behind `DnsZones`, a second provider can be added for failover or replacement without changing the application layer.
