<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Simulated;

use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Registrar\AvailabilityAnswer;
use PaxofiCloud\Integration\Registrar\Simulated\SimulatedAvailability;
use PaxofiCloud\Integration\Registrar\Simulated\SimulatedCheckoutOutage;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-76, PV-T51. */
final class SimulatedAvailabilityTest extends TestCase
{
    public function testItIsNeverBuiltInProduction(): void
    {
        $this->expectException(\LogicException::class);
        new SimulatedAvailability(null, 'production');
    }

    public function testTheTestPrefixesAreAnsweredWithoutAskingTheRealCheck(): void
    {
        $real = new class implements AvailabilityChecker {
            /** @var list<list<string>> */
            public array $asked = [];

            public function checkAvailability(array $domains): array
            {
                $this->asked[] = $domains;

                return array_fill_keys($domains, new AvailabilityAnswer('available', true));
            }
        };
        $answers = (new SimulatedAvailability($real, 'staging'))->checkAvailability(['simulate-premium-a.com', 'simulate-taken-b.com', 'real.cam']);

        self::assertTrue($answers['simulate-premium-a.com']->premium);
        self::assertSame(['taken', false], [$answers['simulate-taken-b.com']->status, $answers['simulate-taken-b.com']->premium]);
        self::assertTrue($answers['real.cam']->premium, 'a real premium name also holds on staging');
        self::assertSame([['real.cam']], $real->asked);

        (new SimulatedAvailability($real, 'staging'))->checkAvailability(['simulate-premium-c.com']);
        self::assertCount(1, $real->asked, 'nothing to ask: the real check is not called');
    }

    public function testWithoutARealCheckOtherNamesAreAvailable(): void
    {
        $answers = (new SimulatedAvailability(null, 'staging'))->checkAvailability(['example.com.ng']);

        self::assertSame(['available', false], [$answers['example.com.ng']->status, $answers['example.com.ng']->premium]);
    }

    public function testAnOutageOfTheDefaultCheckCanBeShown(): void
    {
        // PV-382: a registrar's own check still answers.
        self::assertSame('available', (new SimulatedAvailability(null, 'staging', false))->checkAvailability(['simulate-check-down-a.com'])['simulate-check-down-a.com']->status);
        $this->expectException(RegistrarUnavailable::class);
        (new SimulatedAvailability(null, 'staging'))->checkAvailability(['simulate-check-down-a.com']);
    }

    public function testTheCheckoutOutageFailsOnlyForItsOwnNames(): void
    {
        $outage = new SimulatedCheckoutOutage(new SimulatedAvailability(null, 'staging', false), 'staging');
        self::assertSame('available', $outage->checkAvailability(['example.com'])['example.com']->status);
        try {
            $outage->checkAvailability(['example.com', 'simulate-check-down-a.com']);
            self::fail('expected an outage');
        } catch (RegistrarUnavailable $e) {
            self::assertSame('transport', $e->reason);
        }
        try {
            (new SimulatedCheckoutOutage(null, 'staging'))->checkAvailability(['example.com']);
            self::fail('expected a refusal without a connected registrar');
        } catch (RegistrarUnavailable $e) {
            self::assertSame('credential_missing', $e->reason);
        }
        $this->expectException(\LogicException::class);
        new SimulatedCheckoutOutage(null, 'production');
    }
}
