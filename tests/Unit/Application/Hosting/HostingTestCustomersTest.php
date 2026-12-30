<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Hosting\HostingTestCustomers;
use PaxofiCloud\Application\Operations\Switches\SwitchRefused;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryHostingSalesStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-HOSTING.md HO-94, H-41. */
final class HostingTestCustomersTest extends TestCase
{
    private const string ADA = 'a1000000000000000000000000000001';
    private const string SUPPORT = 'a3000000000000000000000000000003';
    private const string CODE = '123456';
    private const string EMAIL = 'owner@example.test';

    private InMemoryHostingSalesStore $store;
    private InMemoryAuditLog $audit;
    private HostingTestCustomers $customers;

    protected function setUp(): void
    {
        $this->store = new InMemoryHostingSalesStore('test');
        $this->store->owners = [self::EMAIL => str_repeat('c', 32)];
        $this->audit = new InMemoryAuditLog();
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::ADA, 'active', StaffRole::SecurityAdmin);
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $trail = AuditFixtures::trail($this->audit);
        $this->customers = new HostingTestCustomers(
            $this->store,
            new ScriptedRateLimiter(),
            new MutableClock(new \DateTimeImmutable('2026-12-30 09:00:00 UTC')),
            new StaffAuthorizer($directory, $trail),
            static fn (string $staffId, string $code): bool => $code === self::CODE,
            $trail,
        );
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

    /** @param array<string, mixed> $input */
    private function add(array $input): void
    {
        $this->customers->add(self::ADA, AuditFixtures::client(), $input);
    }

    public function testACustomerIsAddedByEmailAndRemovedAgain(): void
    {
        $this->add(['email' => ' Owner@Example.test ', 'code' => self::CODE]);
        self::assertSame([['account_id' => str_repeat('c', 32), 'email' => self::EMAIL, 'added_at' => '2026-12-30T09:00:00+00:00']], $this->customers->all(self::ADA, AuditFixtures::client()));
        self::assertSame(SwitchRefused::ALREADY_LISTED, $this->refusal(fn () => $this->add(['email' => self::EMAIL, 'code' => self::CODE])));

        $this->customers->remove(self::ADA, AuditFixtures::client(), ['account_id' => str_repeat('c', 32), 'code' => self::CODE]);
        self::assertSame([], $this->store->listed);
        self::assertSame(SwitchRefused::CUSTOMER_NOT_FOUND, $this->refusal(fn () => $this->customers->remove(self::ADA, AuditFixtures::client(), ['account_id' => str_repeat('c', 32), 'code' => self::CODE])));

        self::assertContains(AuditEventType::HOSTING_TEST_CUSTOMERS_CHANGED, $this->audit->types());
        self::assertStringNotContainsStringIgnoringCase('example.test', json_encode($this->audit->events, JSON_THROW_ON_ERROR), 'never the email');
    }

    public function testNothingIsAddedWithoutAFreshCodeAKnownCustomerOrRoom(): void
    {
        self::assertSame(SwitchRefused::STEP_UP, $this->refusal(fn () => $this->add(['email' => self::EMAIL, 'code' => '000000'])));
        self::assertSame(SwitchRefused::CUSTOMER_NOT_FOUND, $this->refusal(fn () => $this->add(['email' => 'nobody@example.test', 'code' => self::CODE])));
        foreach ([['email' => 'not an email', 'code' => self::CODE], ['email' => [self::EMAIL], 'code' => self::CODE], ['email' => self::EMAIL], ['email' => self::EMAIL, 'code' => self::CODE, 'more' => 1]] as $input) {
            self::assertSame(SwitchRefused::INVALID, $this->refusal(fn () => $this->add($input)));
        }
        for ($i = 0; $i < HostingTestCustomers::MAX; ++$i) {
            $this->store->listed[sprintf('%032x', $i)] = new \DateTimeImmutable();
        }
        self::assertSame(SwitchRefused::LIST_FULL, $this->refusal(fn () => $this->add(['email' => self::EMAIL, 'code' => self::CODE])));
        self::assertArrayNotHasKey(str_repeat('c', 32), $this->store->listed);
    }

    public function testStaffWhoCannotChangeSwitchesNeitherSeeNorChangeTheList(): void
    {
        foreach ([
            fn () => $this->customers->all(self::SUPPORT, AuditFixtures::client()),
            fn () => $this->customers->add(self::SUPPORT, AuditFixtures::client(), ['email' => self::EMAIL, 'code' => self::CODE]),
            fn () => $this->customers->remove(self::SUPPORT, AuditFixtures::client(), ['account_id' => str_repeat('c', 32), 'code' => self::CODE]),
        ] as $call) {
            try {
                $call();
                self::fail('expected a refusal');
            } catch (StaffPermissionDenied) {
            }
        }
        self::assertSame([], $this->store->listed);
    }
}
