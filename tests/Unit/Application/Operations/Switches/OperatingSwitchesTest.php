<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Operations\Switches;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitches;
use PaxofiCloud\Application\Operations\Switches\OrderScope;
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
    /** @var list<list<string>> */
    private array $alerts = [];
    private bool $ready = true;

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
            function (string $action, OperatingSwitch $switch, string $scope, string $level): void {
                $this->alerts[] = $level === '' ? [$action, $switch->value, $scope] : [$action, $switch->value, $scope, $level];
            },
            $trail,
            $appEnv,
            fn (OperatingSwitch $switch): bool => $switch !== OperatingSwitch::DomainMatching || $this->ready,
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

    /** THREAT-MODEL-EXISTING-DOMAINS.md ED-9: not without the shared emails, neither when asked nor when approved. */
    public function testASwitchWhoseSetUpIsMissingCannotBeTurnedOn(): void
    {
        $this->ready = false;
        self::assertSame(SwitchRefused::NOT_READY, $this->refusal(fn () => $this->request(['switch' => 'domain_matching'])));
        $this->ready = true;
        $id = $this->request(['switch' => 'domain_matching']);
        $this->ready = false;
        $approve = fn () => $this->switches->approve(self::BOLA, AuditFixtures::client(), ['id' => $id, 'code' => self::GOOD_CODE]);
        self::assertSame(SwitchRefused::NOT_READY, $this->refusal($approve));
        self::assertFalse($this->isOn('domain_matching'));
        $this->ready = true;
        $approve();
        self::assertTrue($this->isOn('domain_matching'));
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

    /**
     * @param array<string, mixed> $overrides
     * @return array{applied: bool, id: string, expires_at: ?\DateTimeImmutable}
     */
    private function setLevel(string $scope, string $level, string $staffId = self::ADA, array $overrides = []): array
    {
        return $this->switches->setLevel($staffId, AuditFixtures::client(), [...[
            'switch' => 'new_orders', 'scope' => $scope, 'level' => $level, 'reason' => 'Prices', 'code' => self::GOOD_CODE,
        ], ...$overrides]);
    }

    private function seedLevel(string $scope, string $level): void
    {
        $this->store->setLevel('new_orders', $scope, $level, 'migration', $this->clock->now(), 'x');
    }

    private function level(string $scope): ?string
    {
        return $this->store->switches['new_orders:' . $scope]['level'] ?? null;
    }

    /** OS-16: On, Backup only, Off, Paused; every step down is one person, at once. */
    public function testATighterSettingIsOnePersonAtOnce(): void
    {
        $this->seedLevel('namecheap', 'on');
        foreach (['backup', 'off', 'paused'] as $level) {
            self::assertTrue($this->setLevel('namecheap', $level)['applied']);
            self::assertSame($level, $this->level('namecheap'));
        }

        self::assertSame(['set', 'new_orders', 'namecheap', 'paused'], $this->alerts[2]);
        self::assertContains(AuditEventType::OPERATING_SWITCH_SET, $this->audit->types());
        self::assertSame(SwitchRefused::ALREADY_SET, $this->refusal(fn () => $this->setLevel('namecheap', 'paused')));
    }

    /** OS-16, OS-T9: every step up needs a different person, leaving a pause for Off included. */
    public function testALooserSettingNeedsASecondPerson(): void
    {
        foreach ([['backup', 'on'], ['off', 'on'], ['off', 'backup'], ['paused', 'off'], ['paused', 'backup'], ['paused', 'on']] as [$from, $to]) {
            $this->seedLevel('dynadot', $from);
            $result = $this->setLevel('dynadot', $to);
            self::assertFalse($result['applied']);
            self::assertSame($from, $this->level('dynadot'), 'a request alone changes nothing');
            self::assertSame(SwitchRefused::PENDING, $this->refusal(fn () => $this->setLevel('dynadot', $to, self::BOLA)));
            self::assertSame(SwitchRefused::SELF_APPROVAL, $this->refusal(fn () => $this->switches->approve(self::ADA, AuditFixtures::client(), ['id' => $result['id'], 'code' => self::GOOD_CODE])));

            self::assertSame($to, $this->switches->approve(self::BOLA, AuditFixtures::client(), ['id' => $result['id'], 'code' => self::GOOD_CODE]));
            self::assertSame($to, $this->level('dynadot'));
            $this->clock->advance('+1 hour');
            $this->limiter = new ScriptedRateLimiter();
            $this->setUpKeepingStore();
        }
    }

    private function setUpKeepingStore(): void
    {
        $store = $this->store;
        $this->setUp();
        $this->store = $store;
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::ADA, 'active', StaffRole::SecurityAdmin);
        $directory->add(self::BOLA, 'active', StaffRole::SecurityAdmin);
        $this->switches = $this->service('production', $directory, AuditFixtures::trail($this->audit));
    }

    /** OS-T8: a request made earlier never undoes a tighter setting. */
    public function testATighterSettingCancelsAnOpenRequest(): void
    {
        $this->seedLevel('spaceship', 'backup');
        $id = $this->setLevel('spaceship', 'on')['id'];

        self::assertTrue($this->setLevel('spaceship', 'paused', self::BOLA)['applied']);
        self::assertSame('cancelled', $this->store->changes[$id]['state']);
        self::assertSame(SwitchRefused::NOT_FOUND, $this->refusal(fn () => $this->switches->approve(self::BOLA, AuditFixtures::client(), ['id' => $id, 'code' => self::GOOD_CODE])));
        self::assertSame('paused', $this->level('spaceship'));
    }

    public function testSettingsAreRefusedWhereTheyDoNotFit(): void
    {
        $this->seedLevel(OrderScope::GO54_NIGERIAN, 'on');
        self::assertSame(SwitchRefused::UNAVAILABLE, $this->refusal(fn () => $this->setLevel(OrderScope::GO54_NIGERIAN, 'backup')), 'OS-15: nobody else may sell Nigerian extensions');
        self::assertSame(SwitchRefused::UNAVAILABLE, $this->refusal(fn () => $this->setLevel('connectreseller', 'off')));
        self::assertSame(SwitchRefused::UNAVAILABLE, $this->refusal(fn () => $this->setLevel('namecheap', 'off', overrides: ['switch' => 'renewals'])));
        self::assertSame(SwitchRefused::UNAVAILABLE, $this->refusal(fn () => $this->request(['switch' => 'new_orders', 'scope' => 'namecheap'])), 'no on/off for a switch with settings');
        self::assertSame(SwitchRefused::INVALID, $this->refusal(fn () => $this->setLevel('namecheap', 'sometimes')));
        self::assertSame(SwitchRefused::STEP_UP, $this->refusal(fn () => $this->setLevel('namecheap', 'paused', overrides: ['code' => '000000'])));
        self::assertSame('on', $this->level(OrderScope::GO54_NIGERIAN));

        $this->expectException(StaffPermissionDenied::class);
        $this->setLevel('namecheap', 'paused', self::SUPPORT);
    }

    /** OS-25: Off, Test customers only, On; each step up needs a second person, each step down is at once. */
    public function testHostingSalesStartsOffAndOpensWithTwoPeople(): void
    {
        $hosting = ['switch' => 'hosting_sales'];
        $level = fn (): ?string => $this->store->switches['hosting_sales:']['level'] ?? null;
        foreach (['test', 'on'] as $to) {
            $asked = $this->setLevel('', $to, self::ADA, $hosting);
            self::assertFalse($asked['applied']);
            self::assertSame($to === 'test' ? 'off' : 'test', $level());
            self::assertSame(SwitchRefused::SELF_APPROVAL, $this->refusal(fn () => $this->switches->approve(self::ADA, AuditFixtures::client(), ['id' => $asked['id'], 'code' => self::GOOD_CODE])));
            self::assertSame($to, $this->switches->approve(self::BOLA, AuditFixtures::client(), ['id' => $asked['id'], 'code' => self::GOOD_CODE]));
            self::assertSame($to, $level());
        }
        self::assertTrue($this->setLevel('', 'test', self::BOLA, $hosting)['applied']);
        self::assertTrue($this->setLevel('', 'off', self::BOLA, $hosting)['applied']);
        self::assertSame('off', $level());
    }

    public function testEachSwitchTakesOnlyItsOwnSettings(): void
    {
        $this->seedLevel('namecheap', 'on');
        self::assertSame(SwitchRefused::UNAVAILABLE, $this->refusal(fn () => $this->setLevel('namecheap', 'test')), 'Test is for hosting');
        foreach (['backup', 'paused'] as $level) {
            self::assertSame(SwitchRefused::UNAVAILABLE, $this->refusal(fn () => $this->setLevel('', $level, self::ADA, ['switch' => 'hosting_sales'])));
        }
        self::assertSame(SwitchRefused::UNAVAILABLE, $this->refusal(fn () => $this->request(['switch' => 'hosting_sales', 'scope' => ''])), 'no single on');

        foreach ($this->switches->board(self::SUPPORT, AuditFixtures::client())['switches'] as $row) {
            if ($row['switch'] === 'hosting_sales') {
                self::assertSame(['', 'off', ['on', 'test', 'off']], [$row['scope'], $row['level'], $row['levels']]);
            }
        }
    }

    public function testTheBoardShowsTheSettingAndWhatItMayBe(): void
    {
        $this->seedLevel('namecheap', 'backup');
        $this->setLevel('namecheap', 'on');

        $rows = [];
        $board = $this->switches->board(self::SUPPORT, AuditFixtures::client());
        foreach ($board['switches'] as $row) {
            if ($row['switch'] === 'new_orders' && is_string($row['scope'])) {
                $rows[$row['scope']] = $row;
            }
        }
        self::assertSame(['domainnameapi', 'go54-ng', 'go54', 'namecheap', 'dynadot', 'spaceship'], array_keys($rows));
        self::assertSame('backup', $rows['namecheap']['level']);
        self::assertIsArray($rows['namecheap']['request']);
        self::assertSame('on', $rows['namecheap']['request']['level']);
        self::assertSame('off', $rows['dynadot']['level'], 'OS-18: never set is Off');
        self::assertSame(['on', 'off', 'paused'], $rows['go54-ng']['levels']);
        self::assertSame('on', $board['history'][0]['level']);
    }
}
