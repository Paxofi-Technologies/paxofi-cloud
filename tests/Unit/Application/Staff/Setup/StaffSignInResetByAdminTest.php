<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Staff\Setup;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Staff\Session\StaffSessions;
use PaxofiCloud\Application\Staff\Setup\StaffSignInReset;
use PaxofiCloud\Application\Staff\Setup\StaffSignInResetByAdmin;
use PaxofiCloud\Application\Staff\Setup\StaffSignInResetRefused;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffManagerAlerts;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\ImmediateTransactions;
use PaxofiCloud\Tests\Support\InMemoryStaffCredentialStore;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\InMemoryStaffPasskeyStore;
use PaxofiCloud\Tests\Support\InMemoryStaffSessionStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** "Reset sign-in" on the Staff page (THREAT-MODEL-IDENTITY.md §6.36, T-83, T-84). */
final class StaffSignInResetByAdminTest extends TestCase
{
    private const string ADA = '11111111111111111111111111111111';
    private const string EVE = '22222222222222222222222222222222';
    private const string BOB = '33333333333333333333333333333333';
    private const string CODE = '246810';

    private InMemoryStaffDirectory $directory;
    private InMemoryStaffPasskeyStore $store;
    private InMemoryAuditLog $audit;
    private RecordingOutbox $outbox;
    private ScriptedRateLimiter $limiter;
    private StaffSessions $sessions;
    private StaffSignInResetByAdmin $reset;

    protected function setUp(): void
    {
        $this->directory = new InMemoryStaffDirectory();
        $this->store = new InMemoryStaffPasskeyStore($this->directory);
        $this->audit = new InMemoryAuditLog();
        $this->outbox = new RecordingOutbox();
        $this->limiter = new ScriptedRateLimiter();
        $clock = new MutableClock(new \DateTimeImmutable('2026-12-26 09:00:00 UTC'));
        foreach ([[self::ADA, 'ada', StaffRole::SecurityAdmin], [self::EVE, 'eve', StaffRole::SuperAdmin], [self::BOB, 'bob', StaffRole::Support]] as [$id, $name, $role]) {
            $this->directory->add($id, 'active', $role);
            $email = $name . '@example.test';
            $this->directory->profiles[$id] = ['email' => $email, 'full_name' => ucfirst($name)];
            $this->store->profiles[$id] = ['email' => $email, 'lookup' => hash('sha256', $email), 'name' => ucfirst($name), 'handle' => $id];
        }
        $trail = AuditFixtures::trail($this->audit);
        $this->sessions = new StaffSessions(new InMemoryStaffSessionStore(), $this->directory, $clock);
        $this->reset = new StaffSignInResetByAdmin(
            new StaffSignInReset($this->store, new InMemoryStaffCredentialStore($this->store, $this->directory), $this->sessions, new ImmediateTransactions(), $this->outbox, $clock, $trail),
            new StaffAuthorizer($this->directory, $trail),
            $this->directory,
            static fn (string $staffId, string $code, ClientContext $client): bool => $code === self::CODE,
            $this->limiter,
            new StaffManagerAlerts($this->directory, $this->outbox, new RecordingLogger()),
            $trail,
        );
    }

    private function attempt(string $adminId, string $staffId, string $code = self::CODE): string
    {
        try {
            $this->reset->reset($adminId, $staffId, $code, AuditFixtures::client());
        } catch (StaffSignInResetRefused $e) {
            return $e->reason;
        } catch (StaffPermissionDenied) {
            return 'permission_denied';
        }

        return 'reset';
    }

    public function testAnAdminResetsAMemberWhoGetsTheLinkAndEveryAdminHears(): void
    {
        $this->sessions->issue(self::BOB);

        self::assertSame('reset', $this->attempt(self::ADA, self::BOB));

        self::assertSame('invited', $this->directory->members[self::BOB]);
        self::assertSame([], $this->sessions->listFor(self::BOB));
        self::assertSame([StaffRole::Support], $this->directory->activeRoles(self::BOB));
        self::assertSame(
            [['bob@example.test', EmailTemplates::STAFF_SIGN_IN_RESET], ['ada@example.test', EmailTemplates::STAFF_SIGN_IN_RESET_NOTICE], ['eve@example.test', EmailTemplates::STAFF_SIGN_IN_RESET_NOTICE]],
            array_map(static fn (array $m): array => [$m['to'], $m['template']], $this->outbox->queued),
        );
        self::assertSame(['name' => 'Ada', 'staff_name' => 'Bob', 'by_name' => 'Ada'], $this->outbox->queued[1]['parameters']);
        $token = $this->outbox->queued[0]['parameters']['token'];
        $event = array_slice($this->audit->events, -1)[0] ?? null;
        self::assertNotNull($event);
        self::assertSame([AuditEventType::STAFF_SIGN_IN_RESET, ['subject' => self::BOB, 'via' => 'console', 'actor' => self::ADA, 'sessions_ended' => 1]], [$event->type, $event->details]);
        self::assertStringNotContainsString($token, json_encode([$this->audit->events, $this->outbox->queued[1], $this->outbox->queued[2]], JSON_THROW_ON_ERROR));
        self::assertSame('not_active', $this->attempt(self::ADA, self::BOB), 'already back to set up');
    }

    public function testNobodyElseIsReset(): void
    {
        $answers = [
            $this->attempt(self::BOB, self::ADA),
            $this->attempt(self::ADA, self::ADA),
            $this->attempt(self::ADA, self::EVE),
            $this->attempt(self::EVE, self::ADA),
            $this->attempt(self::ADA, str_repeat('9', 32)),
            $this->attempt(self::ADA, self::BOB, '000000'),
        ];
        self::assertSame(['permission_denied', 'own_sign_in', 'admin_member', 'admin_member', 'not_active', 'step_up_failed'], $answers);
        $this->directory->addGrant(str_repeat('a', 32), self::BOB, StaffRole::SuperAdmin, 'pending', self::ADA, new \DateTimeImmutable());
        self::assertSame('admin_member', $this->attempt(self::ADA, self::BOB), 'a role that waits for approval counts');
        self::assertSame(['active', 'active', 'active'], array_values($this->directory->members));
        self::assertSame([], $this->outbox->queued);
    }

    public function testWrongCodesAndResetsAreLimited(): void
    {
        $wrong = [];
        for ($i = 0; $i < 5; $i++) {
            $wrong[] = $this->attempt(self::ADA, self::BOB, '000000');
        }
        self::assertSame(array_fill(0, 5, 'step_up_failed'), $wrong);
        self::assertSame('too_many_attempts', $this->attempt(self::ADA, self::BOB), 'the right code comes too late');

        $this->limiter->hits = ['staff:sign_in_reset_member:' . self::BOB => 2];
        try {
            $this->reset->reset(self::EVE, self::BOB, self::CODE, AuditFixtures::client());
            self::fail('expected a refusal');
        } catch (StaffSignInResetRefused $e) {
            self::assertSame(['too_many_attempts', 86400], [$e->reason, $e->retryAfter]);
        }
        self::assertSame('active', $this->directory->members[self::BOB]);
    }
}
