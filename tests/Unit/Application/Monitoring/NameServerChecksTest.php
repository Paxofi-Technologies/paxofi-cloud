<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Monitoring;

use PaxofiCloud\Application\Contracts\NameServerProbe;
use PaxofiCloud\Application\Monitoring\NameServerAnswer;
use PaxofiCloud\Application\Monitoring\NameServerChecks;
use PaxofiCloud\Tests\Support\InMemoryServiceCallLog;
use PaxofiCloud\Tests\Support\MutableClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Checks of our own DNS servers and their backup (THREAT-MODEL-SERVICE-STATUS.md SS-14 to SS-16; SS-T14, SS-T18). */
final class NameServerChecksTest extends TestCase
{
    private const int NOW = 1_797_084_000;
    private const array ADDRESSES = ['ns1' => '93.184.216.1', 'ns2' => '93.184.216.2', 'ns3' => '93.184.216.3'];

    /**
     * @param array<string, NameServerAnswer> $answers
     * @param array<string, string> $addresses
     * @return array<string, string> the recorded outcome by service
     */
    private function outcomes(array $answers, array $addresses = self::ADDRESSES): array
    {
        $log = new InMemoryServiceCallLog();
        $probe = new class ($answers) implements NameServerProbe {
            /** @param array<string, NameServerAnswer> $answers */
            public function __construct(private array $answers)
            {
            }

            public function ask(array $addresses): array
            {
                TestCase::assertNotSame([], $addresses, 'SS-16: nothing is asked while there are no servers');

                return $this->answers;
            }
        };
        (new NameServerChecks($probe, $log, new MutableClock(new \DateTimeImmutable('@' . self::NOW)), $addresses))->run();
        $outcomes = [];
        foreach ($log->records as $record) {
            $outcomes[$record['service']->value] = $record['outcome']->value;
        }

        return $outcomes;
    }

    private static function fresh(int $backupAge = 3_600): NameServerAnswer
    {
        return new NameServerAnswer(self::NOW - 40, self::NOW - $backupAge, 12);
    }

    public function testHealthyServersAndBackup(): void
    {
        self::assertSame(['ns1' => 'ok', 'ns2' => 'ok', 'ns3' => 'ok', 'dns_backup' => 'ok'], $this->outcomes(['ns1' => self::fresh(), 'ns2' => self::fresh(), 'ns3' => self::fresh()]));
    }

    public function testEachKindOfFaultIsTheServersOwn(): void
    {
        self::assertSame(['ns1' => 'no_response', 'ns2' => 'server_error', 'ns3' => 'ok', 'dns_backup' => 'ok'], $this->outcomes(['ns2' => new NameServerAnswer(null, null, 9), 'ns3' => self::fresh()]));
    }

    /** @return iterable<string, array{int, string}> */
    public static function ages(): iterable
    {
        yield 'five minutes old' => [300, 'ok'];
        yield 'older' => [301, 'old_data'];
        yield 'a little ahead' => [-300, 'ok'];
        yield 'far in the future' => [-301, 'old_data'];
    }

    #[DataProvider('ages')]
    public function testTheAgeOfTheTestZone(int $age, string $outcome): void
    {
        self::assertSame($outcome, $this->outcomes(['ns1' => new NameServerAnswer(self::NOW - $age, null, 5)])['ns1']);
    }

    /** @return iterable<string, array{NameServerAnswer, ?string}> */
    public static function backups(): iterable
    {
        yield 'just in time' => [self::fresh(93_600), 'ok'];
        yield 'missed' => [self::fresh(93_601), 'old_data'];
        yield 'none yet' => [new NameServerAnswer(self::NOW, 0, 5), 'old_data'];
        yield 'not told' => [new NameServerAnswer(self::NOW, null, 5), null];
        yield 'only a server with old data knows' => [new NameServerAnswer(self::NOW - 4_000, self::NOW - 90_000_000, 5), null];
    }

    #[DataProvider('backups')]
    public function testTheAgeOfTheBackup(NameServerAnswer $answer, ?string $outcome): void
    {
        self::assertSame($outcome, $this->outcomes(['ns1' => $answer])['dns_backup'] ?? null);
    }

    public function testTheFreshestServerDecidesAboutTheBackup(): void
    {
        $behind = new NameServerAnswer(self::NOW - 250, self::NOW - 100_000, 5);

        self::assertSame('ok', $this->outcomes(['ns1' => $behind, 'ns2' => self::fresh(), 'ns3' => $behind])['dns_backup']);
    }

    public function testNothingIsAskedOrRecordedWithoutServers(): void
    {
        self::assertSame([], $this->outcomes([], []));
    }
}
