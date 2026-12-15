<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Payments;

use PaxofiCloud\Application\Payments\GatewayRefundRefused;
use PaxofiCloud\Integration\Payments\GatewayResponses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** PY-27, PY-19: a refused refund becomes one fixed reason code; the gateway's words go nowhere. */
final class GatewayRefundRefusalTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function answers(): iterable
    {
        yield 'paystack reversed' => ['{"status":false,"message":"Transaction has been fully reversed"}', 'refused_already_refunded'];
        yield 'already refunded' => ['{"status":"error","message":"Transaction has already been refunded"}', 'refused_already_refunded'];
        yield 'balance' => ['{"status":false,"message":"Insufficient balance to process refund"}', 'refused_low_balance'];
        yield 'not settled' => ['{"status":false,"message":"Transaction cannot be refunded at this time. Please try again later"}', 'refused_not_settled'];
        yield 'currency' => ['{"status":false,"message":"Currency not supported for refund"}', 'refused_currency'];
        yield 'amount' => ['{"status":"error","message":"Refund amount exceeds transaction amount"}', 'refused_amount'];
        yield 'not found' => ['{"status":false,"message":"Transaction not found"}', 'refused_unknown_payment'];
        yield 'code field' => ['{"status":false,"message":"Request failed","code":"refunds_not_enabled"}', 'refused_not_allowed'];
        yield 'unknown words' => ['{"status":false,"message":"Something odd happened"}', 'gateway_refused'];
        yield 'not json' => ['<html>Bad request</html>', 'gateway_refused'];
        yield 'empty' => ['', 'gateway_refused'];
        yield 'message not text' => ['{"status":false,"message":{"text":"insufficient balance"}}', 'gateway_refused'];
    }

    #[DataProvider('answers')]
    public function testEachAnswerMapsToOneFixedReason(string $body, string $reason): void
    {
        $refused = GatewayResponses::refundRefusal(400, $body);

        self::assertSame([$reason, 400], [$refused->reason, $refused->httpStatus]);
        self::assertContains($refused->reason, GatewayRefundRefused::REASONS);
        self::assertLessThanOrEqual(32, strlen($refused->reason), 'fits refunds.failure_reason');
        self::assertSame('The gateway refused the refund.', $refused->getMessage(), 'PY-19: never the gateway text');
    }
}
