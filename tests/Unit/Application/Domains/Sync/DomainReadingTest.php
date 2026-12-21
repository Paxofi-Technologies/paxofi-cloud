<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Sync;

use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Registrar\Simulated\SimulatedRegistrar;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-302, PV-308, PV-309; PV-145 unchanged. */
final class DomainReadingTest extends TestCase
{
    public function testTheRenewalCheckAnswersAsBefore(): void
    {
        $request = new RenewalRequest('a.com', 1, new \DateTimeImmutable('2027-04-30T00:00:00Z'));
        $cases = [
            [DomainReading::found(new \DateTimeImmutable('2028-04-30T00:00:00Z')), JobOutcome::SUCCEEDED, null, false],
            [DomainReading::found(new \DateTimeImmutable('2027-04-30T00:00:00Z')), JobOutcome::RETRY, 'renewal_unconfirmed', true],
            [DomainReading::notAtRegistrar(), JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar', false],
            [DomainReading::unknown(DomainReading::CREDENTIAL_MISSING), JobOutcome::NEEDS_STAFF, 'credential_missing', false],
            [DomainReading::unknown(DomainReading::UNAUTHORISED), JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false],
            [DomainReading::unknown(DomainReading::RATE_LIMITED), JobOutcome::RETRY, 'rate_limited', false],
            [DomainReading::unknown(DomainReading::REGISTRAR_ERROR), JobOutcome::RETRY, 'renewal_unconfirmed', true],
        ];
        foreach ($cases as $i => [$reading, $result, $code, $uncertain]) {
            $outcome = $reading->renewalOutcome($request);
            self::assertSame([$result, $code, $uncertain], [$outcome->result, $outcome->code, $outcome->uncertain], "case {$i}");
        }
    }

    public function testCodesAndWhatStopsARegistrar(): void
    {
        self::assertSame('found', DomainReading::found(new \DateTimeImmutable('2028-04-30T03:00:00+03:00'))->storedCode());
        self::assertSame('2028-04-30T00:00:00+00:00', DomainReading::found(new \DateTimeImmutable('2028-04-30T03:00:00+03:00'))->expiry?->format('c'));
        self::assertSame('not_at_registrar', DomainReading::notAtRegistrar()->storedCode());
        self::assertSame('rate_limited', DomainReading::unknown(DomainReading::RATE_LIMITED)->storedCode());
        self::assertTrue(DomainReading::unknown(DomainReading::UNAUTHORISED)->stopsRegistrar());
        self::assertTrue(DomainReading::unknown(DomainReading::CREDENTIAL_MISSING)->stopsRegistrar());
        self::assertFalse(DomainReading::unknown(DomainReading::REGISTRAR_ERROR)->stopsRegistrar());
        self::assertFalse(DomainReading::notAtRegistrar()->stopsRegistrar());

        $this->expectException(\InvalidArgumentException::class);
        DomainReading::unknown('something_else'); // @phpstan-ignore argument.type
    }

    public function testTheSimulatorAnswersEveryCase(): void
    {
        // PV-309.
        $simulator = new SimulatedRegistrar('domainnameapi', 'staging');
        $ours = new \DateTimeImmutable('2027-12-20T10:00:00Z');

        self::assertSame(['found', '2027-12-20'], [$simulator->readDomain('a.com', $ours)->outcome, $simulator->readDomain('a.com', $ours)->expiry?->format('Y-m-d')]);
        self::assertSame('2028-01-19', $simulator->readDomain(SimulatedRegistrar::EXPIRY_DIFFERS . 'a.com', $ours)->expiry?->format('Y-m-d'));
        self::assertSame('not_at_registrar', $simulator->readDomain(SimulatedRegistrar::TRANSFER_OUT_GONE . 'a.com', $ours)->outcome);
        self::assertSame('registrar_error', $simulator->readDomain(SimulatedRegistrar::TIMEOUT . 'a.com', $ours)->code);
    }
}
