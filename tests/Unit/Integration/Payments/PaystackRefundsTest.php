<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Payments;

use PaxofiCloud\Application\Payments\GatewayRefundRefused;
use PaxofiCloud\Application\Payments\GatewayRefundStatus;
use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Payments\RefundHint;
use PaxofiCloud\Application\Payments\RefundPayout;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\GatewayMode;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Integration\Payments\Paystack\PaystackClient;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PAYMENTS.md PY-27, PY-28, PY-30 / PT-49, PT-50, PT-54 for Paystack. */
final class PaystackRefundsTest extends TestCase
{
    private const string REF = 'PXC-01JB8Z5X3R2Q4M6N8P0S2T4V6W';
    private const string REFUND = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string TX = '4099260516';
    private const string TEST_KEY = 'rk_test_' . self::BODY;
    /** Fake key body, assembled from parts (push protection). */
    private const string BODY = '0a1b2c3d' . '0a1b2c3d' . '0a1b2c3d' . '0a1b2c3d' . '0a1b2c3d';

    private FakeProviderTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
    }

    private function client(): PaystackClient
    {
        return new PaystackClient($this->transport, new StaticCredentialSource(['paystack-staging' => json_encode(['secret_key' => self::TEST_KEY, 'webhook_signing_secret' => 'whsec_' . self::BODY], JSON_THROW_ON_ERROR)]), 'paystack-staging', GatewayMode::Test, new FixedClock(new \DateTimeImmutable('2026-12-29T12:00:00Z')));
    }

    private static function payout(int $minor = 500_000): RefundPayout
    {
        return new RefundPayout(self::REFUND, str_repeat('b', 32), str_repeat('c', 32), Gateway::Paystack, PaymentReference::fromString(self::REF), self::TX, new Money($minor, Currency::NGN), null, 0, new \DateTimeImmutable('2026-12-09T10:00:00Z'));
    }

    /** @return array<string, mixed> */
    private static function refundData(string $status = 'pending', int $amount = 500_000): array
    {
        return [
            'id' => 3018284, 'domain' => 'test', 'status' => $status, 'amount' => $amount, 'currency' => 'NGN',
            'transaction' => ['id' => (int) self::TX, 'reference' => self::REF], 'merchant_note' => 'PaxofiCloud refund ' . self::REFUND,
            'customer' => ['email' => 'ada@example.test'],
        ];
    }

    public function testRefundNamesTheVerifiedTransactionInSubunitsWithOurIdInTheNote(): void
    {
        $this->transport->expect('POST', '/refund', 200, ['status' => true, 'message' => 'Refund has been queued for processing', 'data' => self::refundData()]);

        $refund = $this->client()->refund(self::payout());

        self::assertSame(['transaction' => self::TX, 'amount' => '500000', 'currency' => 'NGN', 'merchant_note' => 'PaxofiCloud refund ' . self::REFUND], $this->transport->sent[0]['request']->json);
        self::assertSame('3018284', $refund->gatewayRefundId);
        self::assertSame(GatewayRefundStatus::Pending, $refund->status);
        self::assertSame(self::TX, $refund->gatewayTransactionId);
        self::assertTrue($refund->matches(self::payout()));
        self::assertFalse($refund->matches(self::payout(400_000)), 'PT-49: another amount is not ours');
    }

    public function testADefiniteNoIsRefusedAndAnUnknownAnswerIsNot(): void
    {
        $this->transport->expect('POST', '/refund', 400, ['status' => false, 'message' => 'Transaction has been fully reversed']);
        try {
            $this->client()->refund(self::payout());
            self::fail('a 400 is a definite no');
        } catch (GatewayRefundRefused $e) {
            self::assertSame(['refused_already_refunded', 400], [$e->reason, $e->httpStatus]);
            self::assertStringNotContainsString('reversed', $e->getMessage(), 'PY-19: the gateway text is not carried');
        }
        foreach ([[500, 'provider_error'], [429, 'rate_limited'], [401, 'unauthorised']] as [$status, $reason]) {
            $this->transport->expect('POST', '/refund', $status, ['status' => false]);
            try {
                $this->client()->refund(self::payout());
                self::fail('status ' . $status);
            } catch (GatewayUnavailable $e) {
                self::assertSame($reason, $e->reason);
            }
        }
        $this->transport->expectFailure('POST', '/refund');
        try {
            $this->client()->refund(self::payout());
            self::fail('a timeout is unknown');
        } catch (GatewayUnavailable $e) {
            self::assertSame('transport', $e->reason);
        }
    }

    public function testStatusMapsOnlyProcessedToCompletedAndFailedToFailed(): void
    {
        foreach (['processed' => GatewayRefundStatus::Completed, 'failed' => GatewayRefundStatus::Failed, 'pending' => GatewayRefundStatus::Pending, 'processing' => GatewayRefundStatus::Pending, 'needs-attention' => GatewayRefundStatus::Pending] as $status => $expected) {
            $this->transport->expect('GET', '/refund/3018284', 200, ['status' => true, 'data' => self::refundData($status)]);
            self::assertSame($expected, $this->client()->refundStatus('3018284', Currency::NGN)->status, $status);
        }
    }

    public function testAnAnswerAboutAnotherRefundOrTheOtherModeIsRefused(): void
    {
        $other = self::refundData();
        $other['id'] = 999;
        $this->transport->expect('GET', '/refund/3018284', 200, ['status' => true, 'data' => $other]);
        try {
            $this->client()->refundStatus('3018284', Currency::NGN);
            self::fail('another refund');
        } catch (GatewayUnavailable $e) {
            self::assertSame('malformed', $e->reason);
        }
        $live = self::refundData();
        $live['domain'] = 'live';
        $this->transport->expect('GET', '/refund/3018284', 200, ['status' => true, 'data' => $live]);
        try {
            $this->client()->refundStatus('3018284', Currency::NGN);
            self::fail('other mode');
        } catch (GatewayUnavailable $e) {
            self::assertSame('key_mode_mismatch', $e->reason);
        }
    }

    public function testLookupListsTheTransactionsRefundsWithTheirNotes(): void
    {
        $this->transport->expect('GET', '/refund', 200, ['status' => true, 'data' => [self::refundData('processed'), self::refundData('pending', 100) + ['merchant_note' => 'manual']]], ['transaction' => self::TX, 'currency' => 'NGN', 'perPage' => '50']);

        $refunds = $this->client()->refundsFor(self::TX, Currency::NGN);

        self::assertCount(2, $refunds);
        self::assertSame('PaxofiCloud refund ' . self::REFUND, $refunds[0]->note);
        self::assertSame(GatewayRefundStatus::Completed, $refunds[0]->status);
    }

    public function testOnlyTheIdStatusAmountAndNoteAreKept(): void
    {
        $this->transport->expect('POST', '/refund', 200, ['status' => true, 'data' => self::refundData()]);

        $refund = $this->client()->refund(self::payout());

        self::assertStringNotContainsString('ada@example.test', serialize($refund), 'PT-54: no customer details');
    }

    public function testRefundEventsAreHintsNamingThePaymentByOurReference(): void
    {
        foreach (PaystackClient::REFUND_EVENTS as $event) {
            $body = json_encode(['event' => $event, 'data' => ['status' => 'processed', 'transaction_reference' => self::REF, 'refund_reference' => 'x', 'amount' => 500_000]], JSON_THROW_ON_ERROR);
            $hint = $this->client()->webhookHint($body, ['paystack-signature' => 't=1798545600,v1=whk_1:' . hash_hmac('sha512', '1798545600.' . $body, 'whsec_' . self::BODY)]);
            self::assertInstanceOf(RefundHint::class, $hint, $event);
            self::assertSame(self::REF, $hint->reference?->value);
            self::assertSame($event, $hint->event);
        }
        $foreign = '{"event":"refund.processed","data":{"transaction_reference":"someone-elses"}}';
        self::assertNull($this->client()->webhookHint($foreign, ['paystack-signature' => 't=1798545600,v1=whk_1:' . hash_hmac('sha512', '1798545600.' . $foreign, 'whsec_' . self::BODY)]));
        self::assertSame([], $this->transport->sent, 'PT-50: a webhook never calls the gateway by itself');
    }
}
