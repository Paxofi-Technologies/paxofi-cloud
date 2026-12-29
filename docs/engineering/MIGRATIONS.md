# Database migrations

PaxofiCloud uses its own forward-only migration runner (PCF has none; SRS
OPS-007).

```bash
bin/paxoficloud migrate          # apply pending migrations in order
bin/paxoficloud migrate:status   # exit 0 = up to date, 2 = pending, 1 = history broken
bin/paxoficloud migrate:rollback-check NNNN  # may a release that ends at NNNN run here? 0 = yes, 2 = no
```

## Writing a migration

1. Add `migrations/NNNN_short_description.sql`, numbered one above the highest
   existing file (`0007_create_invoices.sql`). Lower-case snake case only.
2. Plain SQL, one or more statements separated by `;`. Comments (`--`, `#`,
   `/* */`) are fine. `DELIMITER` and stored routines are not supported.
3. **Prefer one schema change per file.** MySQL commits DDL immediately, so a
   file that fails half-way cannot be rolled back automatically.
4. Money columns are `BIGINT` minor units plus a `CHAR(3)` currency. IDs are
   application-generated: `bin2hex(random_bytes(16))` in a `CHAR(32)` ASCII
   column ([ADR-008](../architecture/ADR-008-RECORD-IDENTIFIERS.md)), never
   `AUTO_INCREMENT` for tenant data. Use `utf8mb4` / `utf8mb4_0900_ai_ci` and `InnoDB`.
5. **Remove in two releases** (OPS-007). First a release whose code no longer
   uses the column or table; the migration that removes it goes into a later one.
   Then the release before each migration can still run after it.
6. **Say whether older code still works.** A migration that does more than
   create tables, add ordinary indexes or add columns older code can leave out
   needs one of these on a line of its own:

   ```sql
   -- rollback: no
   -- rollback: yes, no release has read this column since 0101
   ```

   `no` stops the deploy agent from going back past it (deploy threat model
   §12). `RollbackSafetyTest` fails without a line. Think of new values too:
   older code may not know a state that a widened check now allows.
7. Every tenant-owned table has an `account_id` column and an index that
   starts with it (tenant isolation, threat model D-13).

## Rules the runner enforces

| Situation | Result |
|---|---|
| An applied file was edited | Refuses to run (`modified`). Write a new migration instead. |
| An applied file was deleted | Refuses to run (`missing`). |
| A new file is numbered below the newest applied one | Refuses to run. Renumber it. |
| Another deploy is already migrating | Refuses to run (MySQL `GET_LOCK`). |
| A statement fails | Stops, reports file and statement number; the file is not recorded as applied. |

Each applied migration is recorded in `schema_migrations` with its SHA-256
checksum, UTC timestamp and duration.

## Fixing a failed migration

Because applied files are immutable, fix forward: correct the failed file
**only if it was never recorded as applied**, otherwise add a new migration
that repairs the schema. Never edit `schema_migrations` by hand in staging or
production.
