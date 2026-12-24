<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Dns;

use PaxofiCloud\Integration\Dns\NameServerAddresses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-SERVICE-STATUS.md SS-16, SS-T16. */
final class NameServerAddressesTest extends TestCase
{
    public function testThreePublicAddressesInOrder(): void
    {
        self::assertSame(['ns1' => '93.184.216.1', 'ns2' => '93.184.216.2', 'ns3' => '8.8.4.4'], NameServerAddresses::fromSetting('93.184.216.1, 93.184.216.2,8.8.4.4'));
        self::assertSame([], NameServerAddresses::fromSetting(' '));
    }

    /** @return iterable<string, array{string}> */
    public static function refused(): iterable
    {
        yield 'two' => ['93.184.216.1,93.184.216.2'];
        yield 'four' => ['93.184.216.1,93.184.216.2,93.184.216.3,93.184.216.4'];
        yield 'twice the same' => ['93.184.216.1,93.184.216.1,93.184.216.3'];
        yield 'private' => ['93.184.216.1,10.77.0.10,93.184.216.3'];
        yield 'loopback' => ['127.0.0.1,93.184.216.2,93.184.216.3'];
        yield 'metadata' => ['93.184.216.1,93.184.216.2,169.254.169.254'];
        yield 'a name' => ['ns1.paxoficloud.com,93.184.216.2,93.184.216.3'];
        yield 'IPv6' => ['2606:4700::1,93.184.216.2,93.184.216.3'];
        yield 'with a port' => ['93.184.216.1:53,93.184.216.2,93.184.216.3'];
    }

    #[DataProvider('refused')]
    public function testAnythingElseIsRefused(string $setting): void
    {
        $this->expectException(\InvalidArgumentException::class);
        NameServerAddresses::fromSetting($setting);
    }
}
