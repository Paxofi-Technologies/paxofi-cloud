<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Hosting\HostingChangeRefused;
use PaxofiCloud\Application\Hosting\HostingRenewalRun;
use PaxofiCloud\Application\Hosting\HostingServicesAdmin;
use PaxofiCloud\Application\Hosting\HostingStepUp;
use PaxofiCloud\Application\Hosting\HostingSuspender;
use PaxofiCloud\Application\Hosting\HostingSuspensionRun;
use PaxofiCloud\Application\Hosting\HostingWriteGuard;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Application\Payments\NewPaymentAttempt;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\RecordingLock;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;

/** Hosting that is late, stopped or over, with the worker that stops it. */
abstract class HostingSuspensionTestCase extends HostingIntegrationTestCase
{
    protected const string DOMAIN = 'simulate-verified-shop.com';

    protected RecordingOutbox $outbox;
    /** @var list<string> */
    protected array $alerts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->outbox = new RecordingOutbox();
    }

    protected function renew(): void
    {
        (new HostingRenewalRun($this->renewals, $this->renewalInvoices(), new RecordingLock(), $this->outbox, AuditFixtures::trail(), $this->clock, static function (): void {
        }))->runOnce();
    }

    /** A worker that has just started, so nothing it does may depend on what it remembers. */
    protected function stop(): int
    {
        $switches = $this->createStub(SwitchReader::class);
        $switches->method('isOn')->willReturnCallback(fn (): bool => $this->writes);

        return (new HostingSuspensionRun(
            $this->suspensions,
            $this->closures,
            new HostingSuspender($this->servers, $this->accounts, new HostingWriteGuard(true, $switches)),
            $this->outbox,
            AuditFixtures::trail(),
            $this->clock,
            function (string $order, string $code): void {
                $this->alerts[] = $code;
            },
            function (int $wanted, int $running): void {
                $this->alerts[] = "held {$wanted} of {$running}";
            },
        ))->runOnce();
    }

    /** Hosting whose renewal was invoiced and reminded, so many days after its paid period ended. */
    protected function late(int $days, string $domain = self::DOMAIN): string
    {
        $id = $this->hosted($domain);
        $this->days(355);
        $this->renew();
        $this->days(10);
        $this->renew();
        $this->days($days);

        return $id;
    }

    /** @return array{string, ?string, ?string} state, why it is suspended on the server, paid until */
    protected function now(string $serviceId): array
    {
        $row = self::rows("SELECT s.state, a.suspend_reason, DATE(s.paid_until) AS until FROM hosting_services s JOIN hosting_simulated_accounts a ON a.user_name = s.user_name WHERE s.id = '{$serviceId}'")[0];
        self::assertIsString($row['state']);
        self::assertTrue($row['suspend_reason'] === null || is_string($row['suspend_reason']));
        self::assertIsString($row['until']);

        return [$row['state'], $row['suspend_reason'], $row['until']];
    }

    protected function state(string $serviceId): string
    {
        return $this->now($serviceId)[0];
    }

    /** @return list<string> */
    protected function told(): array
    {
        $stages = [];
        foreach ($this->outbox->queued as $mail) {
            if ($mail['template'] === EmailTemplates::HOSTING_STATE) {
                $stages[] = $mail['parameters']['stage'];
            }
        }

        return $stages;
    }

    protected function renewalOrder(string $serviceId): string
    {
        $order = $this->renewals->open($serviceId)?->orderId;
        self::assertIsString($order);

        return $order;
    }

    protected function startPaying(string $orderId): string
    {
        $invoice = self::rows("SELECT id, total_minor FROM invoices WHERE order_id = '{$orderId}'")[0];
        self::assertIsString($invoice['id']);
        self::assertIsInt($invoice['total_minor']);
        $id = bin2hex(random_bytes(16));
        $now = $this->clock->now();
        self::assertTrue($this->attempts->create(new NewPaymentAttempt($id, PaymentReference::generate($now), self::ALICE, $invoice['id'], self::ALICE_ID, Gateway::Paystack, Money::of($invoice['total_minor'], 'NGN'), $id, hash('sha256', $id), $now)));

        return $id;
    }

    protected function admin(StaffRole $role = StaffRole::Billing): HostingServicesAdmin
    {
        $staff = new InMemoryStaffDirectory();
        $staff->add(self::STAFF, 'active', $role);
        $staff->add(str_repeat('8', 32), 'active', StaffRole::Support);
        $stepUp = new HostingStepUp(new ScriptedRateLimiter(), static fn (string $staffId, string $code): bool => $code === '123456', AuditFixtures::trail());

        return new HostingServicesAdmin(new StaffAuthorizer($staff, AuditFixtures::trail()), $this->services, $this->suspensions, $this->closures, $stepUp, $this->clock, AuditFixtures::trail(), $this->outbox);
    }

    /** @param \Closure(): void $call */
    protected static function staffRefusal(\Closure $call): string
    {
        try {
            $call();
        } catch (HostingChangeRefused $e) {
            return $e->reason;
        } catch (StaffPermissionDenied) {
            return 'denied';
        }

        return 'done';
    }

    protected static function text(string $sql): string
    {
        $value = array_values(self::rows($sql)[0])[0];
        self::assertIsString($value);

        return $value;
    }
}
