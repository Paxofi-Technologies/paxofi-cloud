<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Payments;

use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Integration\Payments\GatewayResponses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** PY-6, PY-19: a refused checkout link keeps only a valid host name, and only for plain https links. */
final class GatewayUnavailableTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function links(): iterable
    {
        yield 'foreign https host' => ['https://checkout-v2.dev-flutterwave.com/pay/abc?token=1', 'checkout-v2.dev-flutterwave.com'];
        yield 'upper case is lowered' => ['https://Checkout.Evil.Example/x', 'checkout.evil.example'];
        yield 'plain http is not kept' => ['http://evil.example/x', null];
        yield 'credentials are not kept' => ['https://user:pw@evil.example/x', null];
        yield 'a port is not kept' => ['https://evil.example:8443/x', null];
        yield 'an IP address is not kept' => ['https://203.0.113.9/x', null];
        yield 'not a URL' => ['javascript:alert(1)', null];
    }

    #[DataProvider('links')]
    public function testOnlyAValidHostOfAPlainHttpsLinkIsKept(string $url, ?string $host): void
    {
        try {
            GatewayResponses::checkoutUrl($url, ['checkout.flutterwave.com']);
            self::fail('accepted');
        } catch (GatewayUnavailable $e) {
            self::assertSame('unexpected_checkout_url', $e->reason);
            self::assertSame($host, $e->host);
        }
    }

    public function testOtherReasonsNeverCarryAHost(): void
    {
        self::assertNull((new GatewayUnavailable('malformed', 'evil.example'))->host);
        self::assertNull((new GatewayUnavailable('unexpected_checkout_url', 'evil.example/path'))->host);
    }
}
