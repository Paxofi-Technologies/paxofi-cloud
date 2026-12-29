<?php

declare(strict_types=1);

namespace PaxofiCloud\Cli;

use Paxofi\Core\Contracts\Command;
use PaxofiCloud\Infrastructure\Migrations\Migration;
use PaxofiCloud\Infrastructure\Migrations\MigrationError;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\MigrationState;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\RollbackSafety;

/**
 * `bin/paxoficloud migrate:rollback-check NNNN`: may a release whose newest
 * migration is NNNN run on this database? Exit 0 = yes, 2 = no (each reason on
 * a line `rollback blocked by NNNN_name`), 1 = could not tell. It is run by the
 * newer release, which holds every applied file; it applies no migration.
 */
final readonly class MigrateRollbackCheckCommand implements Command
{
    public function __construct(
        private Migrator $migrator,
        private MigrationLoader $loader,
        private string $directory,
        private Console $console,
        private RollbackSafety $safety = new RollbackSafety(),
    ) {
    }

    public function name(): string
    {
        return 'migrate:rollback-check';
    }

    public function execute(array $arguments): int
    {
        $newest = $arguments[0] ?? null;
        if (count($arguments) !== 1 || !is_string($newest) || preg_match('/^\d{4,8}$/', $newest) !== 1) {
            $this->console->error('Usage: migrate:rollback-check <newest migration number of the older release>');

            return 1;
        }

        try {
            $files = $this->loader->load($this->directory);
            $rows = $this->migrator->status($files);
        } catch (MigrationError $error) {
            $this->console->error('Cannot read migrations: ' . $error->getMessage());

            return 1;
        }

        /** @var array<string, Migration> $byVersion */
        $byVersion = array_column($files, null, 'version');
        $blocked = false;
        foreach ($rows as $row) {
            $allowed = match ($row['state']) {
                MigrationState::Pending => true,
                // The file that ran is not here to be read, so nobody can tell.
                MigrationState::Modified, MigrationState::Missing => false,
                MigrationState::Applied => (int) $row['version'] <= (int) $newest
                    || $this->safety->allowsRollback($byVersion[$row['version']]),
            };
            if (!$allowed) {
                $blocked = true;
                $this->console->line(sprintf('rollback blocked by %s_%s', $row['version'], $row['name']));
            }
        }
        if (!$blocked) {
            $this->console->line('rollback allowed');
        }

        return $blocked ? 2 : 0;
    }
}
