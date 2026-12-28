# ADR-007: Server-side sessions in Redis

- **Status:** Accepted. Recorded on 28 Dec 2026 for a decision already in the code (Sprint 1).
- **Scope:** Customer and staff sign-in sessions (SRS IAM-009, IAM-010). Details: `docs/security/THREAT-MODEL-IDENTITY.md` D-2, D-6, §6.11, §6.18, §6.21.
- **Date:** 2026-12-28 (recorded)

## Context

A signed-in session must end at once when a password is reset, a device is removed or a staff member is disabled. PCF has no session support.

## Decision

1. Sessions are kept **on the server, in Redis**. The browser holds only a random 256-bit identifier in a cookie that scripts cannot read.
2. Redis stores the **SHA-256 of that identifier**, never the identifier, so a copy of Redis cannot be used to sign in.
3. Customers and staff have separate cookies (`__Host-pc_sid`, `__Host-pc_staff`), separate Redis prefixes and separate classes. One is never accepted in place of the other.
4. Time limits are checked in our code as well as by Redis expiry:

| | Unused for | At most |
|---|---|---|
| Customer | 30 minutes | 12 hours |
| Staff | 15 minutes | 8 hours |

5. A staff session is checked against the staff record on every request, so disabling someone takes effect at once.

## Alternatives

| Option | Why not |
|---|---|
| Signed tokens (JWT) held by the browser | Cannot be ended early without a server-side list, which is a session store again |
| Sessions in MySQL | A database write on almost every request, for data that is short-lived |
| PHP's built-in sessions | No separate customer and staff rules, hashed storage or list of devices without replacing most of it |

## Consequences

- **If Redis is down, nobody can sign in or stay signed in.** It is a required service and `/health/ready` reports it. In production it writes to disk (`appendonly`), so a restart keeps sessions.
- If Redis data is lost, everyone signs in again. No order, payment or customer record is lost.
- **Rollback:** the application uses the `SessionStore` and `StaffSessionStore` interfaces, so the storage can be replaced. A change signs everyone out once.
