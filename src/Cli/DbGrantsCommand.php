<?php

declare(strict_types=1);

namespace PaxofiCloud\Cli;

use Paxofi\Core\Contracts\Command;
use PaxofiCloud\Infrastructure\Database\GrantsRefused;
use PaxofiCloud\Infrastructure\Database\RuntimeGrants;

/**
 * `bin/paxoficloud db:grants <runtime-user>` — run as the schema owner after
 * `migrate`: resets the runtime user's privileges to RuntimeGrants::POLICY
 * (threat model §6.22). Exit 2 when a table has no policy.
 *
 * `--older-release` is for the deploy agent going back to this release (deploy
 * pipeline threat model §12): tables added since then get no access instead.
 */
final readonly class DbGrantsCommand implements Command
{
    public function __construct(private RuntimeGrants $grants, private Console $console)
    {
    }

    public function name(): string
    {
        return 'db:grants';
    }

    public function execute(array $arguments): int
    {
        $option = $arguments[1] ?? null;
        if (count($arguments) > 2 || ($option !== null && $option !== '--older-release')) {
            $this->console->error('Usage: db:grants <runtime-user> [--older-release]');

            return 1;
        }

        try {
            $result = $this->grants->apply($arguments[0] ?? '', $option !== null);
        } catch (GrantsRefused $e) {
            $this->console->error('db:grants refused: ' . $e->getMessage());

            return 2;
        }
        $this->console->line(sprintf('Runtime grants applied: %d table(s), %d with access.', $result['tables'], $result['granted']));

        return 0;
    }
}
