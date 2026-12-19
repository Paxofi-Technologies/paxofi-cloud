<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Checkout;

use PaxofiCloud\Application\Checkout\NewOrderLine;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-141: a renewal line names its domain and makes no privacy choice; PV-260, PV-261: a transfer line carries a sealed code. */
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

    public function testATransferLineDescribesItselfAndKeepsItsPrivacyChoice(): void
    {
        $sealed = str_repeat('A', 60);
        $line = new NewOrderLine('shop.com', 1_320_000, 99_000, 1_650_000, 'domainnameapi', 800, 'USD', str_repeat('f', 32), WhoisPrivacy::Public, new \DateTimeImmutable('2026-12-20'), sealedAuthCode: $sealed);

        self::assertSame(['domain_transfer_in', 'Domain transfer: shop.com (includes 1 year)'], [$line->kind(), $line->description()]);
        self::assertSame(WhoisPrivacy::Public, $line->privacy);
    }

    public function testATransferLineNeedsASealedShapeAndIsNeverARenewal(): void
    {
        foreach (['too-short', 'has spaces in it and is long enough to pass the length rule', str_repeat('A', 601)] as $bad) {
            try {
                new NewOrderLine('shop.com', 1, 0, 1, 'domainnameapi', 1, 'USD', str_repeat('f', 32), sealedAuthCode: $bad);
                self::fail('accepted ' . $bad);
            } catch (\InvalidArgumentException) {
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        new NewOrderLine('shop.com', 1, 0, 1, 'domainnameapi', 1, 'USD', str_repeat('f', 32), renewsDomainId: str_repeat('a', 32), sealedAuthCode: str_repeat('A', 60));
    }
}
