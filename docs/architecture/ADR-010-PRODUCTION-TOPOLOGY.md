# ADR-010: Production runs on one replaceable server

- **Status:** Accepted by the CEO on 29 Dec 2026. Records how production was built in December 2026, before it is rebuilt in January 2027.
- **Scope:** Where production runs and how its parts are separated (SRS NFR-002, NFR-003, OPS-006). Customer DNS servers are ADR-003; hosting servers are separate machines. Details: `docs/security/THREAT-MODEL-DEPLOY-PIPELINE.md` §10, `infra/production/`, `deploy/production/`.
- **Date:** 2026-12-29

## Context

PaxofiCloud launches with few customers and is run by a very small team. It takes real payments and holds provider keys, so separation and recovery matter from the first day. Many servers cost more and give more to patch, watch and get wrong.

## Decision

1. **One Hetzner Cloud server in Germany** runs the whole application with Docker Compose, in its own Hetzner project. Staging is a separate server with separate credentials.
2. **No open inbound ports.** Customers and staff come through a Cloudflare Tunnel. The staff console also has Cloudflare Access in front of it. Outgoing calls use one fixed address, kept when the server is replaced, because registrars and gateways allow-list it.
3. **Separate containers for separate powers.** The web, mail, provider and payments processes run from the same image but each gets only its own keys. MySQL and Redis are on an internal network without internet access. Only nginx is published, and only to the server itself.
4. **The server is built from code and never changed by hand.** OpenTofu creates it. A small deploy agent, reached with one restricted key through the tunnel, accepts a fixed list of commands. A changed server definition means a new server.
5. **Production takes only a release that passed staging,** and only with the CEO's approval. `rollback` goes back to the previous release (§12).
6. **Recovery is a new server plus a backup.** Encrypted backups leave the server every hour, and Hetzner keeps daily copies of the whole server. Loading a backup into a new server is §13.
7. **Real registrations, DNS changes and hosting changes are off** until each is switched on with an approved run.

## Alternatives

| Option | Why not now |
|---|---|
| Database on a second server, or a managed database | Better protection against losing one machine, but more cost, another network path to protect, and the site still stops when either part does |
| Two application servers behind a load balancer | Needs the database and Redis moved out first; not justified before there is real traffic |
| Kubernetes | Far more to run and secure than this team and load need |
| Serverless or a platform service | Long-running workers, a fixed outgoing address and strict key separation are harder there |

## Consequences

- **One server is one point of failure.** If it stops, the portal, the staff console, payments and provisioning stop. Customers' domains, DNS and hosted websites do not depend on it.
- **Up to one hour of data can be lost.** NFR-002 asks for 15 minutes; the choice between them (decision D4) is the CEO's and still open.
- **Every release has a short interruption,** although OPS-006 asks for none.
- **Security:** somebody who takes over the server itself can reach every container. The controls are no inbound ports, the fixed command list, hardened containers and rebuilding instead of repairing.
- **Operations:** the outside uptime check and the backup alert must be on before launch, because nothing on the server can report that the server is down.
- **Rollback of this decision:** the application needs only MySQL, Redis and a container host, so parts can move to other machines without rewriting it.

**Look again when** any of these is true: customers need a promised uptime, 15 minutes of data loss becomes a requirement, the server stays above 70% of its memory or processor for a week, or a release interruption is noticed by customers. The first step is then moving MySQL to its own server with a live copy.
