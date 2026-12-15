<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\NameServers;

use PaxofiCloud\Application\Domains\NameServers\DomainNameServersRefused;
use PaxofiCloud\Application\Domains\NameServers\NameServerHosts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The host list a customer may ask for (THREAT-MODEL-PROVISIONING.md PV-167; PV-T98). */
final class NameServerHostsTest extends TestCase
{
    public function testTwoToFourHostsAreTrimmedLowerCasedAndKeptInOrder(): void
    {
        self::assertSame(['ns1.host.net', 'ns2.host.net'], NameServerHosts::parse(['ns1.host.net', "ns2.host.net\n"], 'example.com'));
        self::assertSame(['ns2.host.net', 'ns1.host.net'], NameServerHosts::parse([' NS2.Host.net ', 'ns1.host.net'], 'example.com'));
        self::assertSame(['a.b.co', 'c.d.co', 'e.f.co', 'xn--bcher-kva.example.org'], NameServerHosts::parse(['a.b.co', 'c.d.co', 'e.f.co', 'xn--bcher-kva.example.org'], 'example.com'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalid(): iterable
    {
        yield 'one host' => [['ns1.host.net']];
        yield 'five hosts' => [['a.host.net', 'b.host.net', 'c.host.net', 'd.host.net', 'e.host.net']];
        yield 'not a list' => [['a' => 'ns1.host.net', 'b' => 'ns2.host.net']];
        yield 'a string' => ['ns1.host.net,ns2.host.net'];
        yield 'duplicates in another case' => [['ns1.host.net', 'NS1.host.net']];
        yield 'an IPv4 address' => [['ns1.host.net', '192.0.2.1']];
        yield 'an IPv6 address' => [['ns1.host.net', '2001:db8::1']];
        yield 'a URL' => [['ns1.host.net', 'https://ns2.host.net']];
        yield 'a port' => [['ns1.host.net', 'ns2.host.net:53']];
        yield 'a single label' => [['ns1.host.net', 'localhost']];
        yield 'a space inside' => [['ns1.host.net', 'ns2 .host.net']];
        yield 'a newline inside' => [['ns1.host.net', "ns2\n.host.net"]];
        yield 'non-ASCII' => [['ns1.host.net', 'ns2.bücher.de']];
        yield 'too long' => [['ns1.host.net', str_repeat('a', 63) . '.' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', 63) . '.com']];
        yield 'not a string' => [['ns1.host.net', 42]];
        yield 'a leading hyphen' => [['ns1.host.net', '-ns2.host.net']];
    }

    #[DataProvider('invalid')]
    public function testAnythingElseIsRefusedBeforeItIsStored(mixed $value): void
    {
        try {
            NameServerHosts::parse($value, 'example.com');
            self::fail('accepted');
        } catch (DomainNameServersRefused $e) {
            self::assertSame(DomainNameServersRefused::INVALID, $e->reason);
        }
    }

    public function testAHostAtOrUnderTheDomainNeedsGlueAndIsRefused(): void
    {
        foreach ([['ns1.example.com', 'ns2.host.net'], ['ns1.host.net', 'example.com']] as $hosts) {
            try {
                NameServerHosts::parse($hosts, 'example.com');
                self::fail('accepted');
            } catch (DomainNameServersRefused $e) {
                self::assertSame(DomainNameServersRefused::NEEDS_GLUE, $e->reason);
            }
        }
        // Only the domain itself and names under it: a look-alike is a different domain.
        self::assertSame(['ns1.notexample.com', 'ns2.example.com.ng'], NameServerHosts::parse(['ns1.notexample.com', 'ns2.example.com.ng'], 'example.com'));
    }

    public function testTheSameHostsInAnotherOrderAreTheSameList(): void
    {
        self::assertTrue(NameServerHosts::same(['b.host.net', 'a.host.net'], ['a.host.net', 'b.host.net']));
        self::assertFalse(NameServerHosts::same(['a.host.net', 'b.host.net'], ['a.host.net', 'c.host.net']));
        self::assertSame(['a.host.net', 'b.host.net'], NameServerHosts::split(NameServerHosts::join(['a.host.net', 'b.host.net'])));
    }

    public function testOnlyRegistrarsWithABuiltCallAreOffered(): void
    {
        foreach (['domainnameapi', 'dynadot', 'spaceship', 'namecheap', 'go54'] as $registrar) {
            self::assertNull(NameServerHosts::unchangeableReason($registrar), 'PV-165, PV-203, PV-211');
        }
        foreach (['retired', 'unknown', ''] as $registrar) {
            self::assertSame(NameServerHosts::UNAVAILABLE, NameServerHosts::unchangeableReason($registrar));
        }
    }
}
