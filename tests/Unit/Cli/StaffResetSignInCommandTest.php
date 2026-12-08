<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Cli;

use PaxofiCloud\Application\Staff\Session\StaffSessions;
use PaxofiCloud\Application\Staff\Setup\StaffSignInReset;
use PaxofiCloud\Cli\StaffResetSignInCommand;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\ConsoleStreams;
use PaxofiCloud\Tests\Support\ImmediateTransactions;
use PaxofiCloud\Tests\Support\InMemoryStaffSessionStore;
use PaxofiCloud\Tests\Support\StaffPasskeyFixtures;
use PHPUnit\Framework\TestCase;

/** `staff:reset-sign-in` (THREAT-MODEL-IDENTITY.md §6.30): exit codes, and the link and address never printed. */
final class StaffResetSignInCommandTest extends TestCase
{
    public function testResetsAnActiveMemberAndRefusesAnyoneElse(): void
    {
        $f = new StaffPasskeyFixtures();
        $ada = $f->invitations->bootstrap('ada@example.test', 'Ada Lovelace', AuditFixtures::client());
        $f->activate($f->lastToken());
        $reset = new StaffSignInReset($f->store, $f->credentials, new StaffSessions(new InMemoryStaffSessionStore(), $f->directory, $f->clock), new ImmediateTransactions(), $f->outbox, $f->clock, AuditFixtures::trail($f->audit));
        $command = static fn (ConsoleStreams $streams): StaffResetSignInCommand => new StaffResetSignInCommand(static fn (): StaffSignInReset => $reset, $streams->console());

        $streams = new ConsoleStreams();
        self::assertSame('staff:reset-sign-in', $command($streams)->name());
        self::assertSame(1, $command($streams)->execute([]));
        self::assertSame(1, $command($streams)->execute(['ada@example.test', 'extra']));

        $streams = new ConsoleStreams();
        self::assertSame(0, $command($streams)->execute(['ada@example.test']));
        self::assertStringContainsString('staff_id=' . $ada, $streams->output());
        self::assertStringNotContainsString('ada@example.test', $streams->output());
        self::assertStringNotContainsString($f->lastToken(), $streams->output());

        $streams = new ConsoleStreams();
        self::assertSame(2, $command($streams)->execute(['ada@example.test']), 'now invited, so not active');
        self::assertStringContainsString('refused: not_active', $streams->errors());
    }
}
