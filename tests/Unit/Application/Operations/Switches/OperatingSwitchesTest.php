<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Operations\Switches;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitches;
use PaxofiCloud\Application\Operations\Switches\SwitchRefused;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\ImmediateTransactions;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\InMemorySwitchStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-OPERATING-SWITCHES.md OS-6, OS-7, OS-11; OS-T1, OS-T2, OS-T5, OS-T6, OS-T8. */
final class OperatingSwitchesTest extends TestCase
{
    private const string ADA = 'a1000000000000000000000000000001';
    private const string BOLA = 'a2000000000000000000000000000002';
    private const string SUPPORT = 'a3000000000000000000000000000003';
    private const string GOOD_CODE = '123456';

    private InMemorySwitchStore $store;
    private ScriptedRateLimiter $limiter;
    private MutableClock $clock;
    private InMemoryAuditLog $audit;
    private OperatingSwitches $switches;
    /** @var list<array{string, string, string}> */
    private array $alerts = [];

    protected function setUp(): void
    {
        $this->store = new InMemorySwitchStore();
        $this->limiter = new ScriptedRateLimiter();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-20 09:00:00 UTC'));
        $this->audit = new InMemoryAuditLog();
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::ADA, 'active', StaffRole::SecurityAdmin);
        $directory->add(self::BOLA, 'active', StaffRole::SecurityAdmin);
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $trail = AuditFixtures::trail($this->audit);
        $this->switches = $this->service('production', $directory, $trail);
    }

    private function service(string $appEnv, InMemoryStaffDirectory $directory, \PaxofiCloud\Application\Audit\AuditTrail $trail): OperatingSwitches
    {
        return new OperatingSwitches(
            $this->store,
            new ImmediateTransactions(),
            $this->limiter,
            $this->clock,
            new StaffAuthorizer($directory, $trail),
            static fn (string $staffId, string $code, ClientContext $client): bool => $code === self::GOOD_CODE,
            function (string $action, OperatingSwitch $switch, string $scope): void {
                $this->alerts[] = [$action, $switch->value, $scope];
            },
            $trail,
            $appEnv,
        );
    }

    /** @param array<string, mixed> $overrides */
    private function request(array $overrides = [], string $staffId = self::ADA): string
    {
        return $this->switches->requestOn($staffId, AuditFixtures::client(), [...[
            'switch' => 'registrar_writes', 'scope' => '', 'reason' => 'Launch week', 'code' => self::GOOD_CODE,
        ], ...$overrides])['id'];
    }

    private function refusal(callable $call): string
    {
        try {
            $call();
        } catch (SwitchRefused $e) {
            return $e->reason;
        }
        self::fail('expected a refusal');
    }

    private function isOn(string $switch, string $scope = ''): bool
    {
        return ($this->store->switches[$switch . ':' . $scope]['on'] ?? false) === true;
    }

    public function testTwoPeopleTurnASwitchOn(): void
    {
        $id = $this->request();
        self::assertFalse($this->isOn('registrar_writes'), 'a request alone changes nothing');

        $this->switches->approve(self::BOLA, AuditFixtures::client(), ['id' => $id, 'code' => self::GOOD_CODE]);

        self::assertTrue($this->isOn('registrar_writes'));
        self::assertSame('approved', $this->store->changes[$id]['state']);
        self::assertSame(self::BOLA, $this->store->changes[$id]['decided_by']);
        self::assertSame([['requested', 'registrar_writes', ''], ['turned_on', 'registrar_writes', '']], $this->alerts);
        self::assertContains(AuditEventType::OPERATING_SWITCH_REQUESTED, $this->audit->types());
        self::assertContains(AuditEventType::OPERATING_SWITCH_ON, $this->audit->types());
    }

    public function testTheRequesterCannotApproveTheirOwnRequest(): void
    {
        $id = $this->request();

        self::assertSame(SwitchRefused::SELF_APPROVAL, $this->refusal(fn () => $this->switches->approve(self::ADA, AuditFixtures::client(), ['id' => $id, 'code' => self::GOOD_CODE])));
        self::assertFalse($this->isOn('registrar_writes'));
        self::assertContains(AuditEventType::OPERATING_SWITCH_REFUSED, $this->audit->types());
    }

    public function testEveryChangeNeedsAFreshStepUp(): void
    {
        self::assertSame(SwitchRefused::STEP_UP, $this->refusal(fn () => $this->request(['code' => '000000'])));
        $id = $this->request();
        self::assertSame(SwitchRefused::STEP_UP, $this->refusal(fn () => $this->switches->approve(self::BOLA, AuditFixtures::client(), ['id' => $id, 'code' => '000000'])));
        self::assertSame(SwitchRefused::STEP_UP, $this->refusal(fn () => $this->switches->turnOff(self::BOLA, AuditFixtures::client(), ['switch' => 'registrar_writes', 'scope' => '', 'reason' => 'x', 'code' => 'nope'])));
        self::assertFalse($this->isOn('registrar_writes'));
    }

    public function testSupportCanReadButNotChange(): void
    {
        $board = $this->switches->board(self::SUPPORT, AuditFixtures::client());
        self::assertNotEmpty($board['switches']);

        $this->expectException(StaffPermissionDenied::class);
        $this->request(staffId: self::SUPPORT);
    }

    public function testARequestExpiresAfter24Hours(): void
    {
        $id = $this->request();
        $this->clock->advance('+24 hours');

        self::assertSame(SwitchRefused::EXPIRED, $this->refusal(fn () => $this->switches->approve(self::BOLA, AuditFixtures::client(), ['id' => $id, 'code' => self::GOOD_CODE])));
        self::assertSame('expired', $this->store->changes[$id]['state']);
        self::assertFalse($this->isOn('registrar_writes'));
        self::assertContains(AuditEventType::OPERATING_SWITCH_REQUEST_EXPIRED, $this->audit->types());
        // A new request can be made once the old one expired.
        self::assertNotSame($id, $this->request());
    }

    public function testOneOpenRequestPerSwitch(): void
    {
        $this->request();

        self::assertSame(SwitchRefused::PENDING, $this->refusal(fn () => $this->request(staffId: self::BOLA)));
    }

    public function testOnlyTheRequesterCanCancel(): void
    {
        $id = $this->request();

        self::assertSame(SwitchRefused::NOT_REQUESTER, $this->refusal(fn () => $this->switches->cancel(self::BOLA, AuditFixtures::client(), ['id' => $id, 'code' => self::GOOD_CODE])));
        $this->switches->cancel(self::ADA, AuditFixtures::client(), ['id' => $id, 'code' => self::GOOD_CODE]);

        self::assertSame('cancelled', $this->store->changes[$id]['state']);
        self::assertSame(SwitchRefused::NOT_FOUND, $this->refusal(fn () => $this->switches->approve(self::BOLA, AuditFixtures::client(), ['id' => $id, 'code' => self::GOOD_CODE])));
    }

    public function testOnePersonTurnsASwitchOffAndOpenRequestsAreCancelled(): void
    {
        $id = $this->request();
        $this->switches->approve(self::BOLA, AuditFixtures::client(), ['id' => $id, 'code' => self::GOOD_CODE]);
        $this->clock->advance('+1 hour');
        $pending = $this->request(['switch' => 'renewals', 'scope' => 'namecheap']);

        $this->switches->turnOff(self::ADA, AuditFixtures::client(), ['switch' => 'registrar_writes', 'scope' => '', 'reason' => 'Balance spike', 'code' => self::GOOD_CODE]);
        $this->switches->turnOff(self::BOLA, AuditFixtures::client(), ['switch' => 'renewals', 'scope' => 'namecheap', 'reason' => 'Not yet', 'code' => self::GOOD_CODE]);

        self::assertFalse($this->isOn('registrar_writes'));
        self::assertSame('cancelled', $this->store->changes[$pending]['state'], 'OS-T8: an earlier request cannot undo a turn-off');
        self::assertSame(SwitchRefused::NOT_FOUND, $this->refusal(fn () => $this->switches->approve(self::BOLA, AuditFixtures::client(), ['id' => $pending, 'code' => self::GOOD_CODE])));
        self::assertSame(SwitchRefused::ALREADY_OFF, $this->refusal(fn () => $this->switches->turnOff(self::ADA, AuditFixtures::client(), ['switch' => 'registrar_writes', 'scope' => '', 'reason' => 'again', 'code' => self::GOOD_CODE])));
        self::assertContains(['turned_off', 'registrar_writes', ''], $this->alerts);
    }

    public function testASwitchThatIsOnCannotBeRequestedAgain(): void
    {
        $id = $this->request();
        $this->switches->approve(self::BOLA, AuditFixtures::client(), ['id' => $id, 'code' => self::GOOD_CODE]);

        self::assertSame(SwitchRefused::ALREADY_ON, $this->refusal(fn () => $this->request(staffId: self::BOLA)));
    }

    public function testOnlyBuiltRegistrarsCanBeSwitched(): void
    {
        // OS-T6: transfers in are not built for any registrar in production yet; renewals are not built at an unknown registrar.
        self::assertSame(SwitchRefused::UNAVAILABLE, $this->refusal(fn () => $this->request(['switch' => 'renewals', 'scope' => 'nosuchregistrar'])));
        self::assertSame(SwitchRefused::UNAVAILABLE, $this->refusal(fn () => $this->request(['switch' => 'registrar_writes', 'scope' => 'namecheap'])));
        foreach (OperatingSwitch::TransfersIn->scopes('production') as $scope) {
            self::assertTrue(OperatingSwitch::TransfersIn->allows($scope, 'production'));
        }
        self::assertFalse(OperatingSwitch::TransfersIn->allows('nosuchregistrar', 'production'));
    }

    public function testBadInputIsRefusedBeforeTheStepUp(): void
    {
        foreach ([
            ['switch' => 'self_destruct'],
            ['scope' => 7],
            ['reason' => ''],
            ['reason' => str_repeat('a', 501)],
            ['reason' => "line\nbreak"],
            ['extra' => 'x'],
        ] as $bad) {
            self::assertSame(SwitchRefused::INVALID, $this->refusal(fn () => $this->request($bad)));
        }
        self::assertSame(SwitchRefused::INVALID, $this->refusal(fn () => $this->switches->approve(self::BOLA, AuditFixtures::client(), ['id' => 'not-an-id', 'code' => self::GOOD_CODE])));
        self::assertSame(SwitchRefused::NOT_FOUND, $this->refusal(fn () => $this->switches->approve(self::BOLA, AuditFixtures::client(), ['id' => str_repeat('f', 32), 'code' => self::GOOD_CODE])));
        self::assertSame([], $this->store->changes);
    }

    public function testTooManyAttemptsAreThrottled(): void
    {
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(SwitchRefused::STEP_UP, $this->refusal(fn () => $this->request(['code' => '000000'])));
        }

        try {
            $this->request();
            self::fail('expected throttling');
        } catch (SwitchRefused $e) {
            self::assertSame(SwitchRefused::THROTTLED, $e->reason);
            self::assertSame(900, $e->retryAfterSeconds);
        }
        self::assertSame([], $this->store->changes);
    }

    public function testTheBoardShowsStatesRequestsCeilingsAndHistory(): void
    {
        $id = $this->request();
        $this->switches->approve(self::BOLA, AuditFixtures::client(), ['id' => $id, 'code' => self::GOOD_CODE]);
        $open = $this->request(['switch' => 'renewals', 'scope' => 'namecheap', 'reason' => 'Reseller topped up']);

        $board = $this->switches->board(self::SUPPORT, AuditFixtures::client());
        $byKey = [];
        foreach ($board['switches'] as $row) {
            self::assertIsString($row['switch']);
            self::assertIsString($row['scope']);
            $byKey[$row['switch'] . ':' . $row['scope']] = $row;
        }

        self::assertTrue($byKey['registrar_writes:']['on']);
        self::assertSame(self::BOLA, $byKey['registrar_writes:']['changed_by']);
        self::assertArrayNotHasKey('ceiling', $byKey['dns_writes:'], 'OS-4: the web tier does not know the deploy setting');
        self::assertFalse($byKey['renewals:namecheap']['on']);
        self::assertIsArray($byKey['renewals:namecheap']['request']);
        self::assertSame($open, $byKey['renewals:namecheap']['request']['id']);
        self::assertSame('Reseller topped up', $byKey['renewals:namecheap']['request']['reason']);
        self::assertSame([$open, $id], array_column($board['history'], 'id'));

        $this->clock->advance('+25 hours');
        $later = $this->switches->board(self::SUPPORT, AuditFixtures::client());
        self::assertSame('expired', $later['history'][0]['state']);
    }

    public function testEveryBuiltScopeIsOnTheBoard(): void
    {
        $board = $this->switches->board(self::ADA, AuditFixtures::client());
        $expected = 0;
        foreach (OperatingSwitch::cases() as $switch) {
            $expected += count($switch->scopes('production'));
        }

        self::assertCount($expected, $board['switches']);
    }
}
