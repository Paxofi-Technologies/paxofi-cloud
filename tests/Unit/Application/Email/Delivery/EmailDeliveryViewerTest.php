<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Email\Delivery;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Contracts\EmailDeliveryReport;
use PaxofiCloud\Application\Email\Delivery\EmailDeliveryFilter;
use PaxofiCloud\Application\Email\Delivery\EmailDeliveryViewer;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** The staff "Email delivery" page (email threat model E-15, M-23). */
final class EmailDeliveryViewerTest extends TestCase
{
    private const string SUPPORT = 'e0000000000000000000000000000000';
    private const string CATALOGUE = 'd0000000000000000000000000000000';

    private InMemoryAuditLog $log;
    private EmailDeliveryViewer $viewer;
    /** @var list<EmailDeliveryFilter> */
    public array $filters = [];

    protected function setUp(): void
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $directory->add(self::CATALOGUE, 'active', StaffRole::Catalogue);
        $this->log = new InMemoryAuditLog();
        $trail = AuditFixtures::trail($this->log);
        $test = $this;
        $report = new class ($test) implements EmailDeliveryReport {
            public function __construct(private EmailDeliveryViewerTest $test)
            {
            }

            public function page(EmailDeliveryFilter $filter, int $limit): array
            {
                $this->test->filters[] = $filter;

                return [[
                    'id' => str_repeat('a', 32), 'template' => 'verify-email', 'status' => 'sent', 'provider' => 'brevo', 'attempts' => 1,
                    'last_error' => null, 'created_at' => '2026-12-11 09:00:00.000000', 'sent_at' => '2026-12-11 09:00:02.000000',
                    'reports' => 1, 'outcome' => 'delivered', 'reason' => null, 'outcome_at' => '2026-12-11 09:00:05.000000',
                ]];
            }

            public function events(string $outboxId): array
            {
                return [];
            }
        };
        $this->viewer = new EmailDeliveryViewer(new StaffAuthorizer($directory, $trail), $report, new ScriptedRateLimiter(), $trail);
    }

    public function testSupportSeesMessagesWithoutAddresses(): void
    {
        $page = $this->viewer->page(self::SUPPORT, [], AuditFixtures::client());

        self::assertSame('delivered', $page['messages'][0]['outcome']);
        self::assertNull($page['next_before']);
        self::assertSame([], $this->log->types(), 'browsing without an address is not a lookup');
    }

    public function testAnAddressLookupIsHashedAndAuditedWithAPrefixOnly(): void
    {
        $this->viewer->page(self::SUPPORT, ['email' => 'Ada@Example.ng'], AuditFixtures::client());
        $this->viewer->page(self::SUPPORT, ['email' => 'Ada@Example.ng'], AuditFixtures::client());

        $hash = hash('sha256', 'ada@example.ng');
        self::assertSame($hash, $this->filters[0]->recipientHash);
        self::assertSame([AuditEventType::EMAIL_DELIVERY_LOOKUP], $this->log->types(), 'once a minute per staff member and address');
        $details = $this->log->events[0]->details;
        self::assertSame(substr($hash, 0, 12), $details['recipient_hash_prefix']);
        self::assertStringNotContainsString('ada@example.ng', strtolower(json_encode($details, JSON_THROW_ON_ERROR)));
    }

    public function testStaffWithoutCustomerViewAreRefused(): void
    {
        $this->expectException(StaffPermissionDenied::class);
        $this->viewer->page(self::CATALOGUE, [], AuditFixtures::client());
    }

    public function testUnknownFiltersAndBadValuesAreRefused(): void
    {
        foreach ([['sort' => 'x'], ['status' => 'bounced'], ['outcome' => 'opened'], ['email' => 'not-an-address'], ['before' => '1']] as $input) {
            try {
                $this->viewer->page(self::SUPPORT, $input, AuditFixtures::client());
                self::fail('accepted ' . json_encode($input));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testEventsNeedAWellFormedOutboxId(): void
    {
        self::assertSame(['events' => []], $this->viewer->events(self::SUPPORT, str_repeat('b', 32), AuditFixtures::client()));
        $this->expectException(\InvalidArgumentException::class);
        $this->viewer->events(self::SUPPORT, '../x', AuditFixtures::client());
    }
}
