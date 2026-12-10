<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Provisioning\Registration;

use PaxofiCloud\Application\Provisioning\Registration\DomainNames;
use PaxofiCloud\Application\Provisioning\Registration\NameServers;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationLine;
use PaxofiCloud\Domain\Money\Currency;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-17, PV-18, PV-24. */
final class RegistrantTest extends TestCase
{
    /** @return iterable<string, array{string, array{string, string}|null}> */
    public static function phones(): iterable
    {
        yield 'Nigeria' => ['+2348012345678', ['234', '8012345678']];
        yield 'United States' => ['+14065550100', ['1', '4065550100']];
        yield 'United Kingdom' => ['+447911123456', ['44', '7911123456']];
        yield 'Russia' => ['+74951234567', ['7', '4951234567']];
        yield 'Ghana' => ['+233201234567', ['233', '201234567']];
        yield 'India' => ['+919812345678', ['91', '9812345678']];
        yield 'no plus' => ['2348012345678', null];
        yield 'leading zero' => ['+0123456789', null];
        yield 'too short after the code' => ['+234123', null];
        yield 'letters' => ['+23480123x5678', null];
    }

    /** @param array{string, string}|null $expected */
    #[DataProvider('phones')]
    public function testPhonesSplitIntoCallingCodeAndNumber(string $e164, ?array $expected): void
    {
        self::assertSame($expected, Registrant::splitPhone($e164));
    }

    private static function line(string $name = 'Ada Obi', string $country = 'NG', ?string $email = 'a@example.com', string $city = 'Lagos', ?string $company = null): RegistrationLine
    {
        return new RegistrationLine('o', 1, 'a', 'x.ng', 1, 1, Currency::NGN, 'go54', $name, $company, '1 Road', ' ', $city, 'Lagos', '100001', $country, '+2348012345678', $email);
    }

    public function testAValidRegistrantIsBuiltAndBlankOptionalsAreDropped(): void
    {
        $r = Registrant::from(self::line(company: '  '));
        self::assertNotNull($r);
        self::assertSame(['Ada', 'Obi', null, null, '100001'], [$r->firstName, $r->lastName, $r->company, $r->address2, $r->postcode]);
        $single = Registrant::from(self::line(name: 'Madonna'));
        self::assertSame(['Madonna', 'Madonna'], [$single?->firstName, $single?->lastName]);
    }

    public function testMissingOrMalformedDetailsAreRefused(): void
    {
        self::assertNull(Registrant::from(self::line(name: '  ')));
        self::assertNull(Registrant::from(self::line(country: 'Nigeria')));
        self::assertNull(Registrant::from(self::line(email: null)));
        self::assertNull(Registrant::from(self::line(email: 'not-an-email')));
        self::assertNull(Registrant::from(self::line(city: "Lagos\nInjected: yes")));
    }

    public function testNameServerSetting(): void
    {
        self::assertSame([], NameServers::fromSetting(''));
        self::assertSame(['ns1.example.net', 'ns2.example.net'], NameServers::fromSetting(' NS1.example.net , ns2.example.net '));
        self::assertNull(NameServers::fromSetting('ns1.example.net'), 'one is not enough');
        self::assertNull(NameServers::fromSetting('a.example.net,b.example.net,c.example.net,d.example.net,e.example.net'));
        self::assertNull(NameServers::fromSetting('ns1.example.net,ns1.example.net'));
        self::assertNull(NameServers::fromSetting('ns1.example.net,http://evil'));
    }

    public function testDomainNames(): void
    {
        foreach (['example.com', 'a-b.com.ng', 'xn--bcher-kva.example', 'x.ng'] as $ok) {
            self::assertTrue(DomainNames::isValid($ok), $ok);
        }
        foreach (['example', 'Example.com', '-a.com', 'a..com', 'a.com.', '../a.com', 'a.123', 'a b.com', str_repeat('a', 64) . '.com'] as $bad) {
            self::assertFalse(DomainNames::isValid($bad), $bad);
        }
        self::assertSame('com.ng', DomainNames::extension('example.com.ng'));
    }
}
