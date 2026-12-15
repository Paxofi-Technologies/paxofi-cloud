<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Payments;

use PaxofiCloud\Application\Payments\GatewayRefundRefused;
use PaxofiCloud\Application\Payments\GatewayRefundStatus;
use PaxofiCloud\Application\Payments\RefundHint;
use PaxofiCloud\Application\Payments\RefundPayout;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\GatewayMode;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Integration\Payments\Flutterwave\FlutterwaveClient;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PAYMENTS.md PY-27, PY-28, PY-30, R-11 / PT-49, PT-50 for Flutterwave. */
final class FlutterwaveRefundsTest extends TestCase
{
    private const string HASH = 'fake-webhook-hash-0123456789abcdef0123';
    private const string REF = 'PXC-01JB8Z5X3R2Q4M6N8P0S2T4V6W';
    private const string REFUND = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string TX = '9231836';
    private const string TEST_KEY = 'FLWSECK_TEST-' . self::BODY . '-X';
    /** Fake key body, assembled from parts (push protection). */
    private const string BODY = '0a1b2c3d' . '0a1b2c3d' . '0a1b2c3d' . '0a1b2c3d';

    private FakeProviderTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
    }

    private function client(): FlutterwaveClient
    {
        $credentials = new StaticCredentialSource(['flutterwave-staging' => json_encode(['secret_key' => self::TEST_KEY, 'webhook_secret_hash' => self::HASH], JSON_THROW_ON_ERROR)]);

        return new FlutterwaveClient($this->transport, $credentials, 'flutterwave-staging', GatewayMode::Test);
    }

    private static function payout(int $minor = 1_250): RefundPayout
    {
        return new RefundPayout(self::REFUND, str_repeat('b', 32), str_repeat('c', 32), Gateway::Flutterwave, PaymentReference::fromString(self::REF), self::TX, new Money($minor, Currency::USD), null, 0, new \DateTimeImmutable('2026-12-09T10:00:00Z'));
    }

    public function testRefundSendsExactDecimalTextAndOurIdInTheComments(): void
    {
        $this->transport->expect('POST', '/transactions/' . self::TX . '/refund', 200, ['status' => 'success', 'message' => 'Transaction refund initiated', 'data' => [
            'id' => 75923, 'tx_id' => (int) self::TX, 'amount_refunded' => '12.50', 'status' => 'pending', 'comments' => 'PaxofiCloud refund ' . self::REFUND,
        ]]);

        $refund = $this->client()->refund(self::payout());

        self::assertSame(['amount' => '12.50', 'comments' => 'PaxofiCloud refund ' . self::REFUND], $this->transport->sent[0]['request']->json);
        self::assertSame('75923', $refund->gatewayRefundId);
        self::assertSame(GatewayRefundStatus::Pending, $refund->status);
        self::assertTrue($refund->matches(self::payout()), 'major units read back exactly, in the payout currency');
    }

    public function testADefiniteNoIsRefused(): void
    {
        $this->transport->expect('POST', '/transactions/' . self::TX . '/refund', 400, ['status' => 'error', 'message' => 'Refund amount exceeds transaction amount']);
        try {
            $this->client()->refund(self::payout());
            self::fail('a 400 is a definite no');
        } catch (GatewayRefundRefused $e) {
            self::assertSame(['refused_amount', 400], [$e->reason, $e->httpStatus]);
        }
    }

    public function testStatusReadsBothFieldStylesAndMapsCompleted(): void
    {
        $this->transport->expect('GET', '/refunds/75923', 200, ['status' => 'success', 'data' => ['id' => 75923, 'TransactionId' => (int) self::TX, 'AmountRefunded' => 12.5, 'status' => 'completed']]);

        $refund = $this->client()->refundStatus('75923', Currency::USD);

        self::assertSame(GatewayRefundStatus::Completed, $refund->status);
        self::assertSame(self::TX, $refund->gatewayTransactionId);
        self::assertTrue($refund->matches(self::payout()));
    }

    public function testThereIsNoLookupByTransaction(): void
    {
        self::assertNull($this->client()->refundsFor(self::TX, Currency::USD), 'R-11');
        self::assertSame([], $this->transport->sent);
    }

    public function testRefundEventsNameTheOriginalTransaction(): void
    {
        foreach ([
            '{"event":"refund.completed","data":{"id":75923,"tx_id":9231836,"status":"completed"}}',
            '{"id":99025,"AmountRefunded":100,"status":"completed","TransactionId":9231836}',
        ] as $body) {
            $hint = $this->client()->webhookHint($body, ['verif-hash' => self::HASH]);
            self::assertInstanceOf(RefundHint::class, $hint, $body);
            self::assertSame(self::TX, $hint->gatewayTransactionId);
            self::assertNull($hint->reference);
        }
        self::assertSame([], $this->transport->sent, 'PT-50: a webhook never calls the gateway by itself');
    }
}
