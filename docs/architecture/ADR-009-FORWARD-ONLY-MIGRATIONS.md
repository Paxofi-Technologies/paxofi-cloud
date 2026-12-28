# ADR-009: Forward-only database migrations

- **Status:** Accepted. Recorded on 28 Dec 2026 for a decision already in the code (Sprint 0, October 2026).
- **Scope:** Every change to the MySQL structure (SRS OPS-007). How to write one: `docs/engineering/MIGRATIONS.md`.
- **Date:** 2026-12-28 (recorded)

## Context

MySQL saves a structure change at once and cannot undo it, so a "down" script gives false comfort and can delete customer data. PCF has no migration tool.

## Decision

1. Migrations are numbered plain SQL files in `migrations/`, applied in order by our own runner, `bin/paxoficloud migrate`. There are no "down" files.
2. An applied file never changes. The runner stores each file's SHA-256 and refuses to run when an applied file was edited or removed, or a new file has a number that is too low.
3. A MySQL lock lets only one run happen at a time.
4. A release migrates first and starts the new version afterwards. If the migration fails, the old version keeps serving. If the new version fails its health check, the old **code** is started again on the **new** structure.
5. So a migration must leave the previous version working: add first, remove later, in a release after the last code that used it. Removing data needs a reason written in the file. The one case so far is `0049`, approved by the CEO.
6. Only the schema owner may change the structure. The application's own database user cannot, and gets its rights again after each migration (`db:grants`).

## Alternatives

| Option | Why not |
|---|---|
| Up and down migrations | Down scripts are rarely tested and cannot bring back deleted data |
| A tool such as Phinx, Doctrine Migrations or Flyway | Another dependency or a Java runtime, for a runner of a few hundred lines |

## Consequences

- A mistake is fixed with a new migration, never by editing history.
- Rule 5 is checked in review, not by a tool. **This is the weak point:** a migration that breaks the previous version would also break the automatic return to it.
- Getting deleted data back means restoring a backup.
