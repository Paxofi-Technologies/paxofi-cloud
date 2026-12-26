<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Hosting;

use PaxofiCloud\Application\Contracts\HostingAccounts;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Application\Hosting\FoundHostingAccount;
use PaxofiCloud\Application\Hosting\HostingService;
use PaxofiCloud\Application\Hosting\HostingSuspender;
use PaxofiCloud\Application\Hosting\HostingWriteGuard;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerState;
use PaxofiCloud\Domain\Hosting\ServiceState;
use PaxofiCloud\Tests\Support\InMemoryHostingServers;
use PaxofiCloud\Tests\Support\ScriptedHostingAccounts;
use PHPUnit\Framework\TestCase;

/** Suspending an account and bringing it back (THREAT-MODEL-HOSTING.md HO-50, HO-52, HO-55; H-29, H-33). */
final class HostingSuspenderTest extends TestCase
{
    private const string USER = 'abcdefgh';
    private const string REASON = 'Overdue invoice PXC-2027-000042';

    private ScriptedHostingAccounts $accounts;
    private InMemoryHostingServers $servers;
    private bool $on = true;

    protected function setUp(): void
    {
        $this->accounts = new ScriptedHostingAccounts();
        $this->accounts->accounts[self::USER] = new FoundHostingAccount('shop-test.com', 'small');
        $this->servers = new InMemoryHostingServers();
        $this->servers->add(new HostingServer(str_repeat('5', 32), 'Web 1', 'web1.hosting.test', ServerState::Open, 200, 80), 'staff', new \DateTimeImmutable('2026-12-26T12:00:00Z'));
    }

    private function run_(?string $reason, bool $simulated = true): string
    {
        $switches = $this->createStub(SwitchReader::class);
        $switches->method('isOn')->willReturnCallback(fn (): bool => $this->on);
        $service = new HostingService(str_repeat('a', 32), str_repeat('b', 32), str_repeat('c', 32), 1, 'shop-test.com', str_repeat('d', 32), 'small', BillingCycle::Annual, str_repeat('5', 32), self::USER, ServiceState::Active, $simulated);

        return (new HostingSuspender($this->servers, $this->accounts, new HostingWriteGuard(true, $switches)))->run($service, $reason);
    }

    private static function fault(string $reason): HostingServerUnreadable
    {
        return new HostingServerUnreadable($reason === 'refused' ? HostingServerUnreadable::REFUSED : HostingServerUnreadable::UNREACHABLE);
    }

    public function testItLooksActsAndLooksAgainAndDoesNothingTwice(): void
    {
        $results = [$this->run_(self::REASON), $this->run_(self::REASON), $this->run_(null), $this->run_(null)];
        self::assertSame(['done', 'done', 'done', 'done'], $results);
        self::assertSame(['find', 'suspend:abcdefgh', 'find', 'find', 'find', 'unsuspend:abcdefgh', 'find', 'find'], $this->accounts->calls);
    }

    public function testALostAnswerIsSettledByLookingAgain(): void
    {
        $this->accounts->changesAnyway = true;
        $this->accounts->faults = ['suspend' => [self::fault('lost')], 'unsuspend' => [self::fault('lost')]];
        $results = [$this->run_(self::REASON), $this->run_(null)];
        self::assertSame(['done', 'done'], $results);
    }

    /** H-29: an account stopped on the server for a reason that is not ours stays stopped. */
    public function testAnAccountSuspendedByHandIsNotBroughtBack(): void
    {
        $this->accounts->accounts[self::USER] = new FoundHostingAccount('shop-test.com', 'small', 'Phishing, ticket 12');
        $results = [$this->run_(null), $this->run_(self::REASON)];
        self::assertSame(['suspended_by_hand', 'done'], $results);
        self::assertSame(['find', 'find'], $this->accounts->calls);
    }

    public function testNothingIsSentWhenSwitchedOffOrTheAccountIsNotAsExpected(): void
    {
        $this->on = false;
        $results = [$this->run_(self::REASON)];
        $this->on = true;
        $results[] = $this->run_(self::REASON, simulated: false);
        $this->accounts->accounts[self::USER] = new FoundHostingAccount('other-test.com', 'small');
        $results[] = $this->run_(self::REASON);
        $this->accounts->accounts = [];
        $results[] = $this->run_(self::REASON);
        self::assertSame(['hosting_writes_off', 'account_differs', 'account_differs', 'account_differs'], $results);
        self::assertNotContains('suspend:abcdefgh', $this->accounts->calls);
    }

    public function testFaultsAreToldApart(): void
    {
        $results = [];
        foreach ([['find', ['lost']], ['find', ['refused']], ['suspend', ['refused']], ['suspend', ['lost']], ['find', [null, 'lost']]] as [$call, $faults]) {
            $this->setUp();
            $this->accounts->faults[$call] = array_map(static fn (?string $f): ?HostingServerUnreadable => $f === null ? null : self::fault($f), $faults);
            $results[] = $this->run_(self::REASON);
        }
        self::assertSame(['server_unreachable', 'server_refused', 'server_refused', 'change_unconfirmed', 'change_unconfirmed'], $results);
    }

    /** H-33: there is no call that could delete an account. */
    public function testNoCallToAServerDeletesAnything(): void
    {
        $methods = array_map(static fn (\ReflectionMethod $m): string => $m->getName(), (new \ReflectionClass(HostingAccounts::class))->getMethods());
        self::assertSame(['changePackage', 'create', 'find', 'mail', 'openLink', 'packageLimits', 'simulated', 'startCertificateCheck', 'suspend', 'unsuspend', 'usage', 'userNameIsFree'], self::sorted($methods));
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        sort($names);

        return $names;
    }
}
