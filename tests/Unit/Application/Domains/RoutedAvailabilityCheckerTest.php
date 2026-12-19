<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains;

use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Domains\RoutedAvailabilityChecker;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Registrar\AvailabilityAnswer;
use PaxofiCloud\Domain\Registrar\CostAmount;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-DOMAIN-PRICING.md GO-14 (5), GO-15 (1), GO-16; GO-T13, GO-T14, GO-T15. */
final class RoutedAvailabilityCheckerTest extends TestCase
{
    /** @return AvailabilityChecker&object{asked: list<list<string>>} */
    private static function checker(?RegistrarUnavailable $fail = null): AvailabilityChecker
    {
        return new class ($fail) implements AvailabilityChecker {
            /** @var list<list<string>> */
            public array $asked = [];

            public function __construct(private ?RegistrarUnavailable $fail)
            {
            }

            public function checkAvailability(array $domains): array
            {
                $this->asked[] = $domains;
                if ($this->fail !== null) {
                    throw $this->fail;
                }

                return array_fill_keys($domains, new AvailabilityAnswer('available'));
            }
        };
    }

    private const array VIA_GO54 = ['ng' => 'go54'];

    public function testNigerianNamesAreCheckedByTheDefaultWhileNoNigerianLookupIsListed(): void
    {
        // GO-16: go54's approved actions have no lookup, so the table is empty and DomainNameAPI answers .ng.
        self::assertSame([], RoutedAvailabilityChecker::LOOKUP_VIA);
        $dna = self::checker();
        $go54 = self::checker();

        $answers = (new RoutedAvailabilityChecker($dna, ['go54' => $go54]))->checkAvailability(['shop.com', 'shop.com.ng', 'shop.ng']);

        self::assertSame([['shop.com', 'shop.com.ng', 'shop.ng']], $dna->asked);
        self::assertSame([], $go54->asked, 'go54 is never asked for a lookup it is not allowed to make');
        self::assertSame('available', $answers['shop.ng']->status);
    }

    public function testAZoneInTheTableGoesOnlyToItsRegistrar(): void
    {
        $dna = self::checker();
        $go54 = self::checker();

        $answers = (new RoutedAvailabilityChecker($dna, ['go54' => $go54], self::VIA_GO54))->checkAvailability(['shop.com', 'shop.com.ng', 'shop.ng', 'shop.org']);

        self::assertSame([['shop.com', 'shop.org']], $dna->asked);
        self::assertSame([['shop.com.ng', 'shop.ng']], $go54->asked);
        self::assertSame(['shop.com', 'shop.org', 'shop.com.ng', 'shop.ng'], array_keys($answers));
    }

    public function testAnotherRegistrarsPremiumPriceIsDroppedForAGo54OnlyExtension(): void
    {
        $premium = new class implements AvailabilityChecker {
            public function checkAvailability(array $domains): array
            {
                return array_fill_keys($domains, new AvailabilityAnswer('available', true, CostAmount::ofMinor(CostCurrency::USD, 120_00)));
            }
        };

        $answers = (new RoutedAvailabilityChecker($premium, []))->checkAvailability(['shop.ng', 'shop.com']);

        self::assertTrue($answers['shop.ng']->premium, 'still premium, so checkout refuses it (CD-23)');
        self::assertNull($answers['shop.ng']->premiumCost, 'DomainNameAPI premium cost is not go54 cost');
        self::assertNotNull($answers['shop.com']->premiumCost, 'any registrar may sell .com, so its price stays');

        $answers = (new RoutedAvailabilityChecker(null, ['go54' => $premium], self::VIA_GO54))->checkAvailability(['shop.ng']);
        self::assertNotNull($answers['shop.ng']->premiumCost, 'the seller answering keeps its own price');
    }

    public function testAMissingRegistrarLeavesItsNamesUnansweredButNeverFallsBack(): void
    {
        $dna = self::checker();
        $answers = (new RoutedAvailabilityChecker($dna, [], self::VIA_GO54))->checkAvailability(['shop.com', 'shop.ng']);

        self::assertSame([['shop.com']], $dna->asked, 'a zone in the table never falls back to the default');
        self::assertSame(['shop.com'], array_keys($answers));

        $go54 = self::checker();
        self::assertSame(['shop.ng'], array_keys((new RoutedAvailabilityChecker(null, ['go54' => $go54], self::VIA_GO54))->checkAvailability(['shop.com', 'shop.ng'])));
    }

    public function testARefusalIsNotHiddenByOtherAnswers(): void
    {
        $answers = (new RoutedAvailabilityChecker(self::checker(), ['go54' => self::checker(new RegistrarUnavailable('unauthorised'))], self::VIA_GO54))
            ->checkAvailability(['shop.com', 'shop.ng', 'shop.com.ng']);

        self::assertSame('available', $answers['shop.com']->status);
        foreach (['shop.ng', 'shop.com.ng'] as $name) {
            self::assertSame('unknown', $answers[$name]->status, 'a failure never reads as available');
            self::assertSame('unauthorised', $answers[$name]->failure);
        }
    }

    public function testOneFailureKeepsTheOtherAnswersAndAllFailingThrows(): void
    {
        $answers = (new RoutedAvailabilityChecker(self::checker(new RegistrarUnavailable('transport')), ['go54' => self::checker()], self::VIA_GO54))->checkAvailability(['shop.com', 'shop.ng']);
        self::assertSame(['shop.ng', 'shop.com'], array_keys($answers));
        self::assertSame('available', $answers['shop.ng']->status);
        self::assertSame('unknown', $answers['shop.com']->status);
        self::assertSame('transport', $answers['shop.com']->failure);
        self::assertNull($answers['shop.ng']->failure);

        $this->expectException(RegistrarUnavailable::class);
        (new RoutedAvailabilityChecker(self::checker(), ['go54' => self::checker(new RegistrarUnavailable('unauthorised'))], self::VIA_GO54))->checkAvailability(['shop.ng']);
    }

    public function testTheCheckBeforeRegistrationNamesTheRegistrarWhoseBreakerItWaitsBehind(): void
    {
        // PV-288: with no zone listed, DomainNameAPI answers every name, Nigerian ones included.
        foreach (['example.com.ng', 'EXAMPLE.NG', 'example.com'] as $domain) {
            self::assertSame(RoutedAvailabilityChecker::DEFAULT_CHECK, RoutedAvailabilityChecker::checkedBy($domain), $domain);
        }
        self::assertSame('domainnameapi', RoutedAvailabilityChecker::DEFAULT_CHECK);
        // A zone listed later is checked, and guarded, by its own registrar.
        self::assertSame('go54', RoutedAvailabilityChecker::checkedBy('example.com.NG', ['ng' => 'go54']));
    }
}
