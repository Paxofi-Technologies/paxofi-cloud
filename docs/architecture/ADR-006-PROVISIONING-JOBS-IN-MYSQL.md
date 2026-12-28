# ADR-006: Provisioning jobs live in MySQL, without a Redis queue

- **Status:** Accepted. Recorded on 28 Dec 2026 for a decision already in the code (Sprint 4, December 2026).
- **Scope:** Work done at providers after payment (SRS PRV-001 to PRV-006, OPS-011). Baseline principles B-04 and B-10. Details: `docs/security/THREAT-MODEL-PROVISIONING.md` PV-1 to PV-14.
- **Date:** 2026-12-28 (recorded)
- **Differs from the plan:** the SRS and the Roadmap say "MySQL state + Redis dispatch". Redis dispatch was not built (PV-14).

## Context

Once a customer has paid, a domain or hosting account must be delivered exactly once, or fail where staff can see it. Provider calls are slow, can time out after they have worked, and cost real money when repeated. PCF's reliable Redis queue has no delivery limit, no delayed jobs and no history.

## Decision

1. **MySQL is the only record of a job.** `provisioning_jobs` holds its state; `provisioning_job_events` is an append-only history.
2. **The order is the outbox.** In one transaction, the worker moves a paid order to `fulfilling` and creates one job per order line. A unique key on order, line and kind stops a second one.
3. **Workers poll and take leases.** A worker claims one due job with `FOR UPDATE SKIP LOCKED`, takes a 10-minute lease and commits before it calls the provider. A result is saved only while its lease token still matches.
4. **Unknown is not failed.** If a worker dies or a handler throws, the job is marked *uncertain*. The handler then checks the provider before acting again, and an uncertain job never ends as `failed`: a person decides.
5. **Limited retries:** at most 6 attempts, with waits of 1, 5, 15, 60 and 240 minutes plus random extra time.

DNS, name server, privacy, lock and contact changes, and the email outbox, use the same claim-from-MySQL pattern in their own tables.

## Alternatives

| Option | Why not |
|---|---|
| PCF's Redis reliable queue | No delivery limit, delays or history; a job and its order could not be saved in one transaction |
| MySQL state with Redis dispatch (the plan) | A second source of truth to keep in step, for a small gain at our volume |
| A separate broker such as RabbitMQ | Another server to run, secure and back up |

## Consequences

- Losing Redis loses no paid work. A database backup contains the jobs.
- Polling adds about a second of delay and a constant small load on MySQL.
- **Security:** jobs hold references only, never customer data or credentials. The web tier cannot run jobs.
- **Review** when polling shows up as real database load, or jobs regularly wait because the worker is busy. Redis could then be added as a wake-up signal only, with MySQL still the record.
