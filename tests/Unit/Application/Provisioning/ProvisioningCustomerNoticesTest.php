<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Provisioning;

use PaxofiCloud\Application\Contracts\ProvisioningNoticeStore;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Provisioning\ClaimedJob;
use PaxofiCloud\Application\Provisioning\ProvisioningCustomerNotices;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-TRANSACTIONAL-EMAIL.md E-19, M-39, M-40. */
final class ProvisioningCustomerNoticesTest extends TestCase
{
    private RecordingOutbox $outbox;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->outbox = new RecordingOutbox();
        $this->logger = new RecordingLogger();
    }

    private function tell(JobKind $kind, ?string $email = 'ada@example.ng', bool $found = true, bool $broken = false): void
    {
        $store = $this->createStub(ProvisioningNoticeStore::class);
        $until = new \DateTimeImmutable('2027-12-27T10:00:00Z');
        $owner = ['owner_email' => $email, 'owner_name' => 'Ada'];
        if ($broken) {
            $store->method('domain')->willThrowException(new \RuntimeException('ada@example.ng'));
        } else {
            $store->method('domain')->willReturn($found ? ['domain' => 'shop.ng', 'until' => $until] + $owner : null);
        }
        $store->method('hosting')->willReturn($found ? ['domain' => 'shop.ng', 'plan' => 'Cloud Start', 'until' => $until] + $owner : null);
        (new ProvisioningCustomerNotices($store, $this->outbox, $this->logger))->succeeded(new ClaimedJob('j1', 'o1', 1, $kind, 1, false, 'token'));
    }

    public function testTheOwnerHearsAboutANewDomainAndNewHosting(): void
    {
        $this->tell(JobKind::DomainRegister);
        $this->tell(JobKind::HostingCreate);

        self::assertSame([EmailTemplates::DOMAIN_REGISTERED, EmailTemplates::HOSTING_READY], array_column($this->outbox->queued, 'template'));
        self::assertSame([
            ['name' => 'Ada', 'domain' => 'shop.ng', 'expires_at' => '2027-12-27T10:00:00Z'],
            ['name' => 'Ada', 'domain' => 'shop.ng', 'plan' => 'Cloud Start', 'paid_until' => '2027-12-27T10:00:00Z'],
        ], array_column($this->outbox->queued, 'parameters'));
    }

    public function testOtherJobsSendNothing(): void
    {
        foreach (JobKind::cases() as $kind) {
            if ($kind !== JobKind::DomainRegister && $kind !== JobKind::HostingCreate) {
                $this->tell($kind);
            }
        }
        self::assertSame([], $this->outbox->queued);
        self::assertSame([], $this->logger->records);
    }

    public function testNoActiveOwnerOrNoRecordIsLoggedOnly(): void
    {
        $this->tell(JobKind::DomainRegister, email: null);
        $this->tell(JobKind::HostingCreate, found: false);
        self::assertSame([], $this->outbox->queued);
        self::assertSame(['provisioning.customer_notice_no_owner', 'provisioning.customer_notice_no_owner'], array_column($this->logger->records, 'message'));
    }

    /** M-40: the job is already recorded; the log names the error class, never its text. */
    public function testAFailureIsLoggedNeverThrown(): void
    {
        $this->tell(JobKind::DomainRegister, broken: true);
        self::assertSame(['provisioning.customer_notice_failed'], array_column($this->logger->records, 'message'));
        self::assertStringNotContainsString('ada@example.ng', json_encode($this->logger->records, JSON_THROW_ON_ERROR));
    }
}
