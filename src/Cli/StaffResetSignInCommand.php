<?php

declare(strict_types=1);

namespace PaxofiCloud\Cli;

use Paxofi\Core\Contracts\Command;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Staff\Setup\StaffSignInReset;
use PaxofiCloud\Application\Staff\Setup\StaffSignInResetRefused;

/**
 * `bin/paxoficloud staff:reset-sign-in <email>` — operator reset of an active
 * staff member's sign-in (THREAT-MODEL-IDENTITY.md §6.30, T-64). The fresh
 * setup link goes by email only; it is never printed, because operator output
 * can end up in CI logs. Exit 2 when no active member has that address.
 */
final readonly class StaffResetSignInCommand implements Command
{
    private const string USAGE = 'usage: staff:reset-sign-in <email>';

    /** @param \Closure(): StaffSignInReset $reset resolved lazily (needs the outbox key) */
    public function __construct(private \Closure $reset, private Console $console)
    {
    }

    public function name(): string
    {
        return 'staff:reset-sign-in';
    }

    public function execute(array $arguments): int
    {
        if (count($arguments) !== 1) {
            $this->console->error(self::USAGE);

            return 1;
        }

        $client = ClientContext::from('127.0.0.1', 'paxoficloud-cli', null, null, null, 'cli-staff-reset-sign-in');
        try {
            $staffId = ($this->reset)()->reset($arguments[0], $client);
        } catch (StaffSignInResetRefused $e) {
            $this->console->error('staff:reset-sign-in refused: ' . $e->reason);

            return 2;
        }
        $this->console->line(sprintf('staff:reset-sign-in done staff_id=%s (sessions ended; setup link sent by email; valid 24 hours)', $staffId));

        return 0;
    }
}
