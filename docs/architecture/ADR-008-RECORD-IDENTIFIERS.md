# ADR-008: Random 128-bit record identifiers, with ULIDs only for payment references

- **Status:** Accepted. CEO decision, 28 Dec 2026, on Claude's advice that it is the best fit and follows accepted practice (see "Accepted practice").
- **Scope:** Primary keys and the identifiers seen in the API (SRS §7.1, §6.4).
- **Date:** 2026-12-28
- **Differs from the plan:** the SRS and the Roadmap say identifiers are ULIDs (26 characters, starting with the time). The code uses random identifiers instead. No earlier record explains the change; this one makes it visible.

## Context

Checked in the code on 28 Dec 2026:

- Record identifiers are 128 random bits written as 32 hexadecimal characters: `bin2hex(random_bytes(16))`, stored as `CHAR(32)` ASCII. This is true of every main table, from the first one that customers use (migration 0002) onwards.
- ULIDs are used in one place: the payment reference `PXC-<ULID>` that Paystack and Flutterwave see (`PaymentReference`).
- Four internal tables use database counters (`AUTO_INCREMENT`), among them the job history and email delivery events.
- No migration has a `CHAR(26)` column. `MIGRATIONS.md` still told engineers to use one; it is corrected together with this record.

## Decision

1. **Keep random 128-bit identifiers** for records, created by the application.
2. **Keep ULIDs for payment references**, where support staff and the gateways gain from an order in time.
3. **Database counters only for internal rows** that are never shown to a customer or put in a customer address.
4. Lists are sorted by a time column, with the identifier only to break ties. Nothing may treat a record identifier as a time.
5. An identifier is never a permission. Access is always checked against the account (threat model D-13).

## Alternatives

| Option | For | Against |
|---|---|---|
| **Random identifiers (chosen)** | In place and tested; reveal nothing, not even when a record was made | New rows land in random places in the index, which slows very large tables |
| Move everything to ULIDs, as the SRS says | Faster inserts in very large tables; sort by time | Changes over 200 columns and every link between them, on live money and domain records, for no gain a customer would see. Shows when each record was created |
| ULIDs for new tables only | No migration | Two formats for good, with mistakes likely wherever they meet |

## Accepted practice

- Random identifiers from the system's secure generator are common practice. UUID version 4 (RFC 9562) has 122 random bits; ours have 128. They are not written in the UUID format.
- OWASP advises identifiers that cannot be guessed, and an access check on every request as the real protection. Rule 5 is that check.
- RFC 9562 also defines time-ordered identifiers (UUID version 7, similar to a ULID), often preferred as keys of very large tables because they insert faster. We accept that cost at our size; the review point below says when to look again.

## Consequences

- No code or data changes. The SRS wording still has to change through change control: §7.1, and requirement API-001, which says "string IDs (ULID)".
- **Security:** both formats are too random to guess. Random ones also hide creation time.
- **Review** when a table reaches tens of millions of rows and inserts become slow. That table can then change on its own.
