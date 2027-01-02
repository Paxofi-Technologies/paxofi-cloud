<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Operations\Switches;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Domains\Dns\DnsWriteAction;
use PaxofiCloud\Application\Domains\Dns\DnsWriteGuard;
use PaxofiCloud\Application\Operations\Switches\CachedOrderLevels;
use PaxofiCloud\Application\Operations\Switches\CachedSwitchReader;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\OrderLevel;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Application\Provisioning\Renewal\DomainRenewer;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
use PaxofiCloud\Application\Operations\Switches\SwitchedRegistrars;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInRequest;
use PaxofiCloud\Application\Registrar\RegistrarAction;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Application\Registrar\RegistrarWritesDisabled;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemorySwitchStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\ScriptedLocker;
use PaxofiCloud\Tests\Support\ScriptedTransferrer;
use PaxofiCloud\Tests\Unit\Integration\Registrar\DomainNameApi\DomainNameApiRegistrarTest;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-OPERATING-SWITCHES.md OS-3, OS-4, OS-5, OS-9; OS-T3, OS-T4. */
final class SwitchReadersTest extends TestCase
{
    private MutableClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-20 09:00:00 UTC'));
    }

    /** @param list<array{switch: string, scope: string}> $on */
    private static function reader(array $on): SwitchReader
    {
        return new class ($on) implements SwitchReader {
            /** @param list<array{switch: string, scope: string}> $on */
            public function __construct(private array $on)
            {
            }

            public function isOn(OperatingSwitch $switch, string $scope = ''): bool
            {
                return in_array(['switch' => $switch->value, 'scope' => $scope], $this->on, true);
            }
        };
    }

    private function trail(InMemoryAuditLog $log): AuditTrail
    {
        return new AuditTrail($log, $this->clock, new RecordingLogger());
    }

    public function testTheReaderCachesFor30SecondsSoATurnOffLandsWithinThat(): void
    {
        $store = new InMemorySwitchStore();
        $store->setSwitch('renewals', 'namecheap', true, 'x', $this->clock->now(), 'c');
        $loads = 0;
        $reader = new CachedSwitchReader(static function () use ($store, &$loads): array {
            $loads++;

            return $store->onSwitches();
        }, $this->clock);

        self::assertTrue($reader->isOn(OperatingSwitch::Renewals, 'namecheap'));
        self::assertFalse($reader->isOn(OperatingSwitch::Renewals, 'spaceship'));
        $store->setSwitch('renewals', 'namecheap', false, 'x', $this->clock->now(), 'd');
        $this->clock->advance('+29 seconds');
        self::assertTrue($reader->isOn(OperatingSwitch::Renewals, 'namecheap'), 'still cached');
        $this->clock->advance('+1 second');
        self::assertFalse($reader->isOn(OperatingSwitch::Renewals, 'namecheap'), 'OS-9: off within 30 seconds');
        self::assertSame(2, $loads);
    }

    public function testAnUnreadableTableMeansEverythingIsOff(): void
    {
        $store = new InMemorySwitchStore();
        $store->setSwitch('registrar_writes', '', true, 'x', $this->clock->now(), 'c');
        $store->fail = true;
        $reader = new CachedSwitchReader(static fn (): array => $store->onSwitches(), $this->clock);

        self::assertFalse($reader->isOn(OperatingSwitch::RegistrarWrites), 'OS-5: fail closed');
        $store->fail = false;
        $this->clock->advance('+30 seconds');
        self::assertTrue($reader->isOn(OperatingSwitch::RegistrarWrites), 'and reads again later');
    }

    public function testRegistrarWritesNeedTheCeilingAndTheSwitch(): void
    {
        $on = self::reader([['switch' => 'registrar_writes', 'scope' => '']]);
        $off = self::reader([]);
        $cases = [
            [true, $on, true],
            [true, $off, false],
            [false, $on, false],
            [false, $off, false],
        ];
        foreach ($cases as [$ceiling, $reader, $allowed]) {
            $log = new InMemoryAuditLog();
            $guard = new RegistrarWriteGuard($ceiling, $this->trail($log), $reader);
            try {
                $guard->check(RegistrarAction::Register, 'namecheap');
                self::assertTrue($allowed);
            } catch (RegistrarWritesDisabled) {
                self::assertFalse($allowed);
            }
            // Reads are never switched.
            $guard->check(RegistrarAction::Availability, 'namecheap');
        }
        // Without a reader (tests, tools) the ceiling alone decides, as before.
        (new RegistrarWriteGuard(true, $this->trail(new InMemoryAuditLog())))->check(RegistrarAction::Register, 'namecheap');
    }

    public function testDnsWritesNeedTheCeilingAndTheSwitch(): void
    {
        $on = self::reader([['switch' => 'dns_writes', 'scope' => '']]);
        $registrarOnly = self::reader([['switch' => 'registrar_writes', 'scope' => '']]);

        self::assertTrue((new DnsWriteGuard(true, $this->trail(new InMemoryAuditLog()), $on))->allows(DnsWriteAction::CreateZone, 'powerdns'));
        self::assertFalse((new DnsWriteGuard(true, $this->trail(new InMemoryAuditLog()), $registrarOnly))->allows(DnsWriteAction::CreateZone, 'powerdns'));
        self::assertFalse((new DnsWriteGuard(false, $this->trail(new InMemoryAuditLog()), $on))->allows(DnsWriteAction::CreateZone, 'powerdns'));
    }

    public function testASwitchedOffRenewalWaitsWithoutReachingTheRegistrar(): void
    {
        $inner = new class implements DomainRenewer {
            /** @var list<string> */
            public array $calls = [];

            public function provider(): string
            {
                return 'namecheap';
            }

            public function simulated(): bool
            {
                return false;
            }

            public function renew(RenewalRequest $request): JobOutcome
            {
                $this->calls[] = 'renew';

                return JobOutcome::succeeded();
            }

            public function confirm(RenewalRequest $request): JobOutcome
            {
                $this->calls[] = 'confirm';

                return JobOutcome::succeeded();
            }
        };
        $request = new RenewalRequest('example.com', 1, new \DateTimeImmutable('2027-03-01'));

        $off = SwitchedRegistrars::renewer($inner, self::reader([['switch' => 'renewals', 'scope' => 'spaceship']]));
        $held = $off->renew($request);
        self::assertSame([JobOutcome::DEFERRED, SwitchedRegistrars::CODE, SwitchedRegistrars::WAIT_SECONDS], [$held->result, $held->code, $held->deferSeconds]);
        self::assertSame(JobOutcome::SUCCEEDED, $off->confirm($request)->result, 'a renewal already sent can still be confirmed');
        self::assertSame(['namecheap', false], [$off->provider(), $off->simulated()]);
        self::assertSame(['confirm'], $inner->calls);

        $on = SwitchedRegistrars::renewer($inner, self::reader([['switch' => 'renewals', 'scope' => 'namecheap']]));
        self::assertSame(JobOutcome::SUCCEEDED, $on->renew($request)->result);
        self::assertSame(['confirm', 'renew'], $inner->calls);
    }

    public function testASwitchedOffTransferWaitsWithoutReachingTheRegistrar(): void
    {
        $inner = new ScriptedTransferrer('domainnameapi');
        $request = new TransferInRequest('example.com', 'Code-12345', 1, WhoisPrivacy::Private, DomainNameApiRegistrarTest::request()->registrant);

        $off = SwitchedRegistrars::transferrer($inner, self::reader([]));
        self::assertSame(JobOutcome::DEFERRED, $off->transfer($request)->result);
        self::assertSame([], $inner->sent);
        self::assertSame(['domainnameapi', false], [$off->provider(), $off->simulated()]);

        $on = SwitchedRegistrars::transferrer($inner, self::reader([['switch' => 'transfers_in', 'scope' => 'domainnameapi']]));
        self::assertSame(JobOutcome::SUCCEEDED, $on->transfer($request)->result);
        self::assertCount(1, $inner->sent);
    }

    public function testTransferOutIsHeldBackButLockingNeverIs(): void
    {
        $inner = new ScriptedLocker('domainnameapi');
        $off = SwitchedRegistrars::locker($inner, self::reader([]));

        self::assertSame(JobOutcome::SUCCEEDED, $off->setLock('example.com', true)->result, 'locking only makes a domain safer');
        self::assertSame(JobOutcome::DEFERRED, $off->setLock('example.com', false)->result);
        $code = $off->authCode('example.com');
        self::assertNull($code->value());
        self::assertSame(JobOutcome::DEFERRED, $code->problem?->result);
        $off->transferOutStatus('example.com');
        self::assertSame([['lock', 'example.com'], ['status', 'example.com']], $inner->calls);
        self::assertSame(['domainnameapi', true], [$off->provider(), $off->simulated()]);

        $on = SwitchedRegistrars::locker($inner, self::reader([['switch' => 'transfers_out', 'scope' => 'domainnameapi']]));
        self::assertSame(JobOutcome::SUCCEEDED, $on->setLock('example.com', false)->result);
        self::assertSame('Code-123456', $on->authCode('example.com')->value());
    }

    /** OS-1: every switch has a label, help text and a scope list; per-registrar switches are scoped to registrars. */
    public function testTheCatalogueIsComplete(): void
    {
        foreach (OperatingSwitch::cases() as $switch) {
            self::assertNotSame('', trim($switch->label()), $switch->value);
            self::assertGreaterThan(40, strlen($switch->help()), $switch->value);
            foreach (['production', 'staging'] as $env) {
                $scopes = $switch->scopes($env);
                if ($switch->perRegistrar()) {
                    self::assertNotContains('', $scopes, $switch->value);
                    foreach ($scopes as $scope) {
                        self::assertMatchesRegularExpression('/^[a-z0-9-]{2,20}$/', $scope);
                    }
                } else {
                    self::assertSame([''], $scopes);
                }
            }
        }
        self::assertSame(['registrar_writes', 'dns_writes', 'renewals', 'transfers_in', 'transfers_out', 'contact_changes', 'new_orders', 'hosting_writes', 'hosting_deletions', 'hosting_sales', 'outside_dns', 'domain_matching', 'top_up', 'bank_transfer_accounts', 'manual_bank_credit', 'password_only_domain_changes', 'abuse_form'], array_column(OperatingSwitch::cases(), 'value'));
    }

    /** OS-15, OS-18, OS-T10, OS-T11. */
    public function testOrderSettingsAreCachedScopedAndPausedWhenUnreadable(): void
    {
        $store = new InMemorySwitchStore();
        $store->setLevel('new_orders', 'go54', 'off', 'x', $this->clock->now(), 'c');
        $store->setLevel('new_orders', 'go54-ng', 'on', 'x', $this->clock->now(), 'c');
        $levels = new CachedOrderLevels(static fn (): array => $store->orderLevels(), $this->clock);

        self::assertSame(OrderLevel::On, $levels->level('go54', 'com.ng'));
        self::assertSame(OrderLevel::On, $levels->level('go54', 'ng'));
        self::assertSame(OrderLevel::Off, $levels->level('go54', 'com'));
        self::assertSame(OrderLevel::Off, $levels->level('namecheap', 'com'), 'never set is Off');

        $store->fail = true;
        self::assertSame(OrderLevel::On, $levels->level('go54', 'ng'), 'cached');
        $this->clock->advance('+30 seconds');
        self::assertSame(OrderLevel::Paused, $levels->level('go54', 'ng'));
        self::assertSame(OrderLevel::Paused, $levels->level('namecheap', 'com'));
        $store->fail = false;
        $this->clock->advance('+30 seconds');
        self::assertSame(OrderLevel::On, $levels->level('go54', 'ng'));
    }
}
