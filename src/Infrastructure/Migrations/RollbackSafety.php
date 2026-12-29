<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Migrations;

/**
 * Whether the release before a migration can still run on the database after
 * it (deploy threat model §12, RB-3 and RB-4).
 *
 * A migration may say so itself, on a line of its own:
 *   -- rollback: no
 *   -- rollback: yes, <why older code still works>
 * Without that line it counts as safe only when it does nothing but create
 * tables, add ordinary indexes, or add columns that older code can leave out.
 * Everything else counts as unsafe, so a forgotten line never allows a rollback.
 */
final readonly class RollbackSafety
{
    public function __construct(private SqlStatementSplitter $splitter = new SqlStatementSplitter())
    {
    }

    public function allowsRollback(Migration $migration): bool
    {
        return $this->mark($migration) ?? $this->onlyAdds($migration);
    }

    /** The migration's own statement, or null when it has none. */
    public function mark(Migration $migration): ?bool
    {
        if (preg_match_all('/^-- rollback:(.*)$/m', $migration->sql, $lines) === 0) {
            return null;
        }
        foreach ($lines[1] as $line) {
            // "yes" needs a reason; anything unclear counts as "no".
            if (preg_match('/^ yes, \S.{9,}$/', rtrim($line)) !== 1) {
                return false;
            }
        }

        return true;
    }

    public function onlyAdds(Migration $migration): bool
    {
        foreach ($this->splitter->split($migration->sql) as $statement) {
            if (!$this->statementOnlyAdds($statement)) {
                return false;
            }
        }

        return true;
    }

    private function statementOnlyAdds(string $statement): bool
    {
        // Quoted text cannot be mistaken for a keyword, a comma or a bracket.
        $sql = preg_replace(['/\'(?:[^\'\\\\]|\\\\.|\'\')*\'/s', '/"(?:[^"\\\\]|\\\\.|"")*"/s', '/`[^`]*`/', '/\s+/'], ["''", "''", 'quoted_name', ' '], $statement);
        if ($sql === null) {
            return false;
        }
        $sql = strtoupper(trim($sql));
        if (preg_match('/^CREATE (TABLE|INDEX) /', $sql) === 1) {
            return true;
        }
        if (preg_match('/^ALTER TABLE \S+ (.+)$/', $sql, $match) !== 1) {
            return false;
        }
        foreach ($this->clauses($match[1]) as $clause) {
            if (!$this->clauseOnlyAdds($clause)) {
                return false;
            }
        }

        return true;
    }

    private function clauseOnlyAdds(string $clause): bool
    {
        if (preg_match('/^ADD (INDEX|KEY) /', $clause) === 1) {
            return true;
        }
        // A new rule on an existing table can refuse what older code writes.
        if (preg_match('/^ADD (?:COLUMN )?(?!CONSTRAINT\b|CHECK\b|UNIQUE\b|PRIMARY\b|FOREIGN\b|FULLTEXT\b|SPATIAL\b|PARTITION\b)[A-Z_][A-Z0-9_]* (.+)$/', $clause, $match) !== 1) {
            return false;
        }
        $definition = $match[1];
        if (preg_match('/\b(UNIQUE|PRIMARY|CHECK|REFERENCES)\b/', $definition) === 1) {
            return false;
        }

        return !str_contains($definition, 'NOT NULL') || preg_match('/\bDEFAULT\b|\bAS \(/', $definition) === 1;
    }

    /** @return list<string> the parts of an ALTER TABLE, split on commas outside brackets */
    private function clauses(string $sql): array
    {
        $clauses = [''];
        $depth = 0;
        foreach (str_split($sql) as $char) {
            $depth += match ($char) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            if ($char === ',' && $depth === 0) {
                $clauses[] = '';
                continue;
            }
            $clauses[array_key_last($clauses)] .= $char;
        }

        return array_map(trim(...), $clauses);
    }
}
