<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Abuse;

use PaxofiCloud\Application\Abuse\ReportedAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-ABUSE-REPORTS.md AB-8, AB-9 (AB-T5): a name is read from text, and nothing is looked up. */
final class ReportedAddressTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function addresses(): iterable
    {
        yield 'a domain' => ['Shop.Example.com.ng', 'shop.example.com.ng'];
        yield 'a web address' => ['https://shop.example.com/login?next=a@b.com', 'shop.example.com'];
        yield 'with a name and a port' => ['http://bank.com:pass@evil.example:8080/x', 'evil.example'];
        yield 'an email address' => ['billing@evil.example', 'evil.example'];
        yield 'a mailto address' => ['mailto:billing@evil.example', 'evil.example'];
        yield 'a domain with a port' => ['evil.example:8443', 'evil.example'];
        yield 'made unclickable' => ['hxxps://evil[.]example/pay', 'evil.example'];
        yield 'a final dot' => ['evil.example.', 'evil.example'];
        yield 'a backslash trick' => ['https://evil.example\\@bank.com', 'evil.example'];
        yield 'letters we do not read' => ['https://bücher.example', null];
        yield 'one label' => ['https://localhost/', null];
        yield 'an IPv6 address' => ['http://[::1]/', null];
        yield 'nothing' => ['://', null];
    }

    #[DataProvider('addresses')]
    public function testTheNameInAnAddress(string $address, ?string $host): void
    {
        self::assertSame($host, ReportedAddress::host($address));
    }

    public function testTheNamesItMayBelongTo(): void
    {
        self::assertSame(['a.shop.com.ng', 'shop.com.ng', 'com.ng'], ReportedAddress::namesAbove('a.shop.com.ng'));
        self::assertCount(10, ReportedAddress::namesAbove(str_repeat('a.', 60) . 'com'));
    }
}
