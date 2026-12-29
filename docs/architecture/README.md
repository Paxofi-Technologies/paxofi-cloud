# Architecture decision register

One line for every architecture decision record (ADR) in this folder. `AdrRegisterTest` fails the build when a record is missing here, or its status here differs from the record.

Reviewed: 28 Dec 2026 ([ClickUp task](https://app.clickup.com/t/86bbupn2c)).

| ADR | Decision | Status |
|---|---|---|
| [ADR-001](ADR-001-APPLICATION-BOUNDARY.md) | Application code is independent of providers and uses PCF through a boundary | Accepted |
| [ADR-002](ADR-002-WEBAUTHN-LIBRARY.md) | `web-auth/webauthn-lib` checks staff passkeys | Accepted |
| [ADR-003](ADR-003-DNS-PROVIDER.md) | Customer DNS runs on our own PowerDNS servers | Accepted |
| [ADR-004](ADR-004-PUBLIC-WEBSITE-STACK.md) | The public website is pre-rendered React and Vite, not Next.js | Accepted |
| [ADR-005](ADR-005-PCF-ADOPTION.md) | PCF v1.1.0 is the only PHP framework | Accepted |
| [ADR-006](ADR-006-PROVISIONING-JOBS-IN-MYSQL.md) | Provisioning jobs live in MySQL, without a Redis queue | Accepted |
| [ADR-007](ADR-007-SESSIONS-IN-REDIS.md) | Sign-in sessions are kept on the server, in Redis | Accepted |
| [ADR-008](ADR-008-RECORD-IDENTIFIERS.md) | Records have random 128-bit identifiers; only payment references are ULIDs | Accepted |
| [ADR-009](ADR-009-FORWARD-ONLY-MIGRATIONS.md) | Database migrations only go forward | Accepted |
| [ADR-010](ADR-010-PRODUCTION-TOPOLOGY.md) | Production runs on one replaceable server, rebuilt from code and a backup | Proposed |

## Rules

- **When:** write an ADR before code that changes security, money, customer isolation, a public contract, how providers are connected, or where production runs.
- **Number:** the next free one, never used again. The file is `ADR-NNN-SHORT-NAME.md`.
- **Contents:** status, scope, date, context, decision, alternatives and consequences, including security, operations and rollback.
- **Status** starts with Proposed, Accepted, Rejected or Superseded.
- **Changing one:** a small change is a dated amendment in the record. A different decision is a new ADR that names the one it replaces, and the old one becomes Superseded. Nothing is deleted.

## Baseline principles from Notion

The [Notion register v1.0](https://app.notion.com/p/3d04cb59f25781fd8724f696c221a59e) (Sept 2026) lists 12 principles, also numbered ADR-001 to ADR-012. **Those numbers do not match the records here:** its ADR-003 is about modular design, ours is about DNS. Code and documents in this repository always mean the records above. Here the Notion principles are called B-01 to B-12, with the same last two digits.

| Principle | Where it is decided or enforced | State on 28 Dec 2026 |
|---|---|---|
| B-01 We own the control plane; providers can be replaced | ADR-001; contracts in `src/Application/Contracts` | In place |
| B-02 PCF is the framework boundary | ADR-005, `LayeringTest` | In place |
| B-03 One modular application before separate services | One code base, with separate worker processes | In place |
| B-04 Provider work is asynchronous, safe to repeat, retried and reconciled | ADR-006 | In place for provisioning; the full nightly reconciliation is Sprint 9 |
| B-05 Customer and provider data have clear owners | Identity threat model D-13, `TenantIsolationRouteTest` | In place |
| B-06 Browsers never call provider APIs | `IMPLEMENTATION-BOUNDARY.md` control 8 | In place; customers are sent only to the gateways' own checkout pages |
| B-07 MySQL holds the records; Redis is for cache and coordination | ADR-006, ADR-007 | In place; Redis also holds sessions |
| B-08 Stable contracts with provider adapters | ADR-001, `src/Integration` | In place |
| B-09 Reseller features on the same foundations | None yet | Not built (Phase 2); needs an ADR first |
| B-10 Orders and payments are separate from delivery | ADR-006, provisioning PV-1 | In place |
| B-11 Credentials stay inside controlled boundaries | `docs/engineering/SECRETS-AND-ACCESS.md`, `PROVIDER-CREDENTIALS.md` | In place |
| B-12 Request IDs, and idempotency keys for important operations | `RequestId`; checkout, payment and top-up controllers | In place |

## Decisions still to record

| Topic | Now | Needed |
|---|---|---|
| Production topology | ADR-010, proposed 29 Dec 2026 | The CEO's decision before production is rebuilt |
| Data retention | Periods are in SRS §7.3 and in several threat models | An ADR once the lawyer and accountant confirm the periods. The SRS says 6 years for audit events; the code keeps them with no end date (`AUDIT-LOG.md`) |
| Email and SMS providers | Email: `THREAT-MODEL-TRANSACTIONAL-EMAIL.md` E-1 and E-14. SMS: not chosen | An ADR when an SMS provider is chosen (Sprint 8, SRS D6) |
| Customer VPS | `THREAT-MODEL-VPS-PROVIDERS.md` | An ADR before Sprint 7 code if the design changes a principle above |
