<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Checkout;

use PaxofiCloud\Application\Checkout\NewOrderLine;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-141: a renewal line names its domain and makes no privacy choice. */
final class NewOrderLineTest extends TestCase
{
    private static function line(?string $renews = null, WhoisPrivacy $privacy = WhoisPrivacy::Private, ?\DateTimeImmutable $consent = null): NewOrderLine
    {
        return new NewOrderLine('shop.com.ng', 1_815_000, 136_125, 1_815_000, 'go54', 1_000_000, 'NGN', str_repeat('f', 32), $privacy, $consent, $renews);
    }

    public function testARegistrationAndARenewalDescribeThemselves(): void
    {
        self::assertSame(['domain_register', 'Domain registration: shop.com.ng (1 year)'], [self::line()->kind(), self::line()->description()]);
        $renew = self::line(str_repeat('a', 32));
        self::assertSame(['domain_renew', 'Domain renewal: shop.com.ng (1 year)'], [$renew->kind(), $renew->description()]);
        self::assertSame(1_951_125, $renew->totalMinor());
    }

    public function testARenewalLineNeedsADomainId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::line('not-an-id');
    }

    public function testARenewalLineCannotPublishTheContact(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::line(str_repeat('a', 32), WhoisPrivacy::Public, new \DateTimeImmutable('2026-12-14'));
    }
}
