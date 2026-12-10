<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains;

use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Domains\RoutedAvailabilityChecker;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Registrar\AvailabilityAnswer;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-DOMAIN-PRICING.md GO-14 (1), (5); GO-T13. */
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

    public function testNigerianNamesGoOnlyToGo54AndTheRestToTheDefault(): void
    {
        $dna = self::checker();
        $go54 = self::checker();

        $answers = (new RoutedAvailabilityChecker($dna, ['go54' => $go54]))->checkAvailability(['shop.com', 'shop.com.ng', 'shop.ng', 'shop.org']);

        self::assertSame([['shop.com', 'shop.org']], $dna->asked);
        self::assertSame([['shop.com.ng', 'shop.ng']], $go54->asked);
        self::assertSame(['shop.com', 'shop.org', 'shop.com.ng', 'shop.ng'], array_keys($answers));
    }

    public function testAMissingRegistrarLeavesItsNamesUnansweredButNeverFallsBack(): void
    {
        $dna = self::checker();
        $answers = (new RoutedAvailabilityChecker($dna, []))->checkAvailability(['shop.com', 'shop.ng']);

        self::assertSame([['shop.com']], $dna->asked, 'shop.ng never went to DomainNameAPI (GO-13)');
        self::assertSame(['shop.com'], array_keys($answers));

        $go54 = self::checker();
        self::assertSame(['shop.ng'], array_keys((new RoutedAvailabilityChecker(null, ['go54' => $go54]))->checkAvailability(['shop.com', 'shop.ng'])));
    }

    public function testOneFailureKeepsTheOtherAnswersAndAllFailingThrows(): void
    {
        $answers = (new RoutedAvailabilityChecker(self::checker(new RegistrarUnavailable('transport')), ['go54' => self::checker()]))->checkAvailability(['shop.com', 'shop.ng']);
        self::assertSame(['shop.ng'], array_keys($answers));

        $this->expectException(RegistrarUnavailable::class);
        (new RoutedAvailabilityChecker(self::checker(), ['go54' => self::checker(new RegistrarUnavailable('unauthorised'))]))->checkAvailability(['shop.ng']);
    }
}
