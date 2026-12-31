<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Identity;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Contracts\CustomerCountSource;
use PaxofiCloud\Application\Identity\CustomerCounts;
use PaxofiCloud\Application\Identity\CustomerTally;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The customer count on the staff Overview (identity §6.38, T-85). */
final class CustomerCountsTest extends TestCase
{
    private const string FINANCE = 'f1000000000000000000000000000001';
    private const string SUPPORT = 's1000000000000000000000000000001';

    private InMemoryAuditLog $audit;
    private RecordingCountSource $source;

    protected function setUp(): void
    {
        $this->audit = new InMemoryAuditLog();
        $this->source = new RecordingCountSource(new CustomerTally(42, 7, 12, 1, 5, 3));
    }

    private function counts(string $now): CustomerCounts
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::FINANCE, 'active', StaffRole::Finance);
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);

        return new CustomerCounts(new StaffAuthorizer($directory, AuditFixtures::trail($this->audit)), $this->source, new MutableClock(new \DateTimeImmutable($now)));
    }

    public function testReportsViewSeesTheCountsAndNothingElse(): void
    {
        $answer = $this->counts('2026-12-31T00:30:00Z')->overview(self::FINANCE, AuditFixtures::client());

        self::assertSame([
            'customers' => 42,
            'new_this_month' => 7,
            'paid' => 12,
            'suspended' => 1,
            'unconfirmed' => 5,
            'test_left_out' => 3,
            'month_start' => '2026-11-30T23:00:00+00:00',
            'counted_at' => '2026-12-31T00:30:00+00:00',
        ], $answer);
        self::assertSame([], $this->audit->types());
    }

    public function testStaffWithoutReportsViewAreRefusedBeforeAnythingIsCountedAndItIsAudited(): void
    {
        try {
            $this->counts('2026-12-31T00:30:00Z')->overview(self::SUPPORT, AuditFixtures::client());
            self::fail('Support holds no reports.view');
        } catch (StaffPermissionDenied) {
        }

        self::assertNull($this->source->since);
        self::assertSame([AuditEventType::STAFF_PERMISSION_DENIED], $this->audit->types());
    }

    /** @return iterable<string, array{string, string}> */
    public static function months(): iterable
    {
        // Lagos is UTC+1 all year: a month starts at 23:00 UTC on the last day of the month before.
        yield 'late on the 31st in UTC is already January in Lagos' => ['2026-12-31T23:30:00Z', '2026-12-31T23:00:00+00:00'];
        yield 'just before midnight in Lagos is still December' => ['2026-12-31T22:59:59Z', '2026-11-30T23:00:00+00:00'];
        yield 'the middle of a month' => ['2027-02-14T12:00:00Z', '2027-01-31T23:00:00+00:00'];
        yield 'a leap-year March' => ['2028-03-01T00:00:00Z', '2028-02-29T23:00:00+00:00'];
    }

    #[DataProvider('months')]
    public function testThisMonthIsTheCalendarMonthInLagos(string $now, string $expected): void
    {
        $answer = $this->counts($now)->overview(self::FINANCE, AuditFixtures::client());

        self::assertSame($expected, $answer['month_start']);
        self::assertSame($expected, $this->source->since?->format(\DateTimeInterface::ATOM));
    }
}

final class RecordingCountSource implements CustomerCountSource
{
    public ?\DateTimeImmutable $since = null;

    public function __construct(private readonly CustomerTally $tally)
    {
    }

    public function tally(\DateTimeImmutable $newSince): CustomerTally
    {
        $this->since = $newSince;

        return $this->tally;
    }
}
