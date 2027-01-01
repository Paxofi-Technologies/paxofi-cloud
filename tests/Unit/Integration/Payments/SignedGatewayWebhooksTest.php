<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Payments;

use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Payments\RefundHint;
use PaxofiCloud\Application\Payments\TransferHint;
use PaxofiCloud\Application\Payments\WebhookHint;
use PaxofiCloud\Application\Payments\WebhookRejected;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Integration\Payments\Paystack\PaystackWebhook;
use PaxofiCloud\Integration\Payments\SignedGatewayWebhooks;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PAYMENTS.md PY-7, PY-30, RK-5, RK-6, WK-1, WK-7. */
final class SignedGatewayWebhooksTest extends TestCase
{
    private const string REF = 'PXC-01JB8Z5X3R2Q4M6N8P0S2T4V6W';
    private const string TX = '9231836';
    /** Fake secret bodies; assembled from parts so no key-shaped literal sits in the repository (push protection). */
    private const string BODY = '0a1b2c3d' . '4e5f6a7b' . '0a1b2c3d' . '4e5f6a7b';
    private const string SIGNING = 'whsec_' . self::BODY;
    private const string HASH = 'hash-' . self::BODY;
    private const string NOW = '2026-12-29T12:00:00Z';

    /** @param array<string, string> $secrets */
    private function webhooks(array $secrets = ['paystack-staging' => self::SIGNING, 'flutterwave-staging' => self::HASH]): SignedGatewayWebhooks
    {
        return new SignedGatewayWebhooks(new StaticCredentialSource($secrets), 'staging', new FixedClock(new \DateTimeImmutable(self::NOW)));
    }

    /** @param array<string, string> $headers */
    private function paystack(string $body, array $headers): WebhookHint|RefundHint|TransferHint|null
    {
        return $this->webhooks()->hint(Gateway::Paystack, $body, $headers);
    }

    /** @param array<string, string> $headers */
    private function flutterwave(string $body, array $headers = ['verif-hash' => self::HASH]): WebhookHint|RefundHint|TransferHint|null
    {
        return $this->webhooks()->hint(Gateway::Flutterwave, $body, $headers);
    }

    private static function sign(string $body, int $offset = 0, string $secret = self::SIGNING): string
    {
        $time = (new \DateTimeImmutable(self::NOW))->getTimestamp() + $offset;

        return hash_hmac('sha512', $time . '.' . $body, $secret);
    }

    /** @return array<string, string> */
    private static function signed(string $body, int $offset = 0): array
    {
        return ['paystack-signature' => 't=' . ((new \DateTimeImmutable(self::NOW))->getTimestamp() + $offset) . ',v1=whk_1a2b:' . self::sign($body, $offset)];
    }

    public function testANewWebhookSignatureCoversTheTimeAndTheRawBody(): void
    {
        $body = '{"event":"charge.success","data":{"id":4099260516,"reference":"' . self::REF . '","status":"success","amount":1773750}}';
        $time = (new \DateTimeImmutable(self::NOW))->getTimestamp();
        $other = 'v1=whk_old:' . hash_hmac('sha512', $time . '.' . $body, 'whsec_' . strrev(self::BODY));
        foreach ([
            self::signed($body),
            self::signed($body, -300),
            self::signed($body, 300),
            ['paystack-signature' => "t={$time},{$other},v1=whk_new:" . self::sign($body)],
            ['paystack-signature' => "v2=later, v1=whk_new:" . self::sign($body) . ", t={$time}"],
        ] as $headers) {
            $hint = $this->paystack($body, $headers);
            self::assertInstanceOf(WebhookHint::class, $hint);
            self::assertSame(self::REF, $hint->reference->value);
        }
    }

    public function testForgedAlteredOrLateNewWebhooksAreRejected(): void
    {
        $body = '{"event":"charge.success","data":{"reference":"' . self::REF . '"}}';
        $time = (new \DateTimeImmutable(self::NOW))->getTimestamp();
        $good = 'v1=whk_1:' . self::sign($body);
        $cases = [
            'no header' => [$body, [], 'signature_missing'],
            'too large' => [str_repeat(' ', 262_145), self::signed($body), 'too_large'],
            'genuine but not JSON' => ['{not json', self::signed('{not json'), 'malformed'],
            'only the old header, RK-6' => [$body, ['x-paystack-signature' => hash_hmac('sha512', $body, 'whsec_' . strrev(self::BODY))], 'signature_missing'],
            'the old header keyed with the signing secret' => [$body, ['x-paystack-signature' => hash_hmac('sha512', $body, self::SIGNING)], 'signature_missing'],
            'another secret' => [$body, ['paystack-signature' => "t={$time},v1=whk_1:" . self::sign($body, 0, 'whsec_' . strrev(self::BODY))], 'signature_invalid'],
            'body only' => [$body, ['paystack-signature' => "t={$time},v1=whk_1:" . hash_hmac('sha512', $body, self::SIGNING)], 'signature_invalid'],
            'altered body' => [$body . ' ', self::signed($body), 'signature_invalid'],
            'altered time' => [$body, ['paystack-signature' => 't=' . ($time + 1) . ',' . $good], 'signature_invalid'],
            'two times' => [$body, ['paystack-signature' => "t={$time},t={$time},{$good}"], 'signature_invalid'],
            'no time' => [$body, ['paystack-signature' => $good], 'signature_invalid'],
            'a time that is not a number' => [$body, ['paystack-signature' => "t={$time}x,{$good}"], 'signature_invalid'],
            'no signature' => [$body, ['paystack-signature' => "t={$time}"], 'signature_invalid'],
            'no key id' => [$body, ['paystack-signature' => "t={$time},v1=" . self::sign($body)], 'signature_invalid'],
            'six signatures' => [$body, ['paystack-signature' => "t={$time}" . str_repeat(',' . $good, 6)], 'signature_invalid'],
            'a huge header' => [$body, ['paystack-signature' => "t={$time},{$good}," . str_repeat('x', 2_048)], 'signature_invalid'],
            'too old' => [$body, self::signed($body, -301), 'signature_expired'],
            'too new' => [$body, self::signed($body, 301), 'signature_expired'],
        ];
        foreach ($cases as $name => [$raw, $headers, $reason]) {
            try {
                $this->paystack($raw, $headers);
                self::fail('accepted: ' . $name);
            } catch (WebhookRejected $e) {
                self::assertSame($reason, $e->reason, $name);
            }
        }
    }

    public function testGenuineEventsWeDoNotActOnGiveNoHint(): void
    {
        foreach ([
            '{"event":"transfer.success","data":{"reference":"' . self::REF . '"}}',
            '{"event":"charge.success","data":{"reference":"someone-elses-ref"}}',
            '{"event":"charge.success","data":{}}',
        ] as $body) {
            self::assertNull($this->paystack($body, self::signed($body)), $body);
        }
    }

    public function testPaystackRefundEventsNameThePaymentByOurReference(): void
    {
        foreach (PaystackWebhook::REFUND_EVENTS as $event) {
            $body = json_encode(['event' => $event, 'data' => ['status' => 'processed', 'transaction_reference' => self::REF, 'refund_reference' => 'x', 'amount' => 500_000]], JSON_THROW_ON_ERROR);
            $hint = $this->paystack($body, self::signed($body));
            self::assertInstanceOf(RefundHint::class, $hint, $event);
            self::assertSame(self::REF, $hint->reference?->value);
            self::assertSame($event, $hint->event);
        }
        $foreign = '{"event":"refund.processed","data":{"transaction_reference":"someone-elses"}}';
        self::assertNull($this->paystack($foreign, self::signed($foreign)));
    }

    public function testFlutterwaveNeedsTheExactSecretHash(): void
    {
        $body = '{"event":"charge.completed","data":{"id":288200108,"tx_ref":"' . self::REF . '","status":"successful"}}';

        $hint = $this->flutterwave($body);
        self::assertInstanceOf(WebhookHint::class, $hint);
        self::assertSame(self::REF, $hint->reference->value);
        foreach ([[[], 'signature_missing'], [['verif-hash' => self::HASH . 'x'], 'signature_invalid'], [['verif-hash' => strtoupper(self::HASH)], 'signature_invalid']] as [$headers, $reason]) {
            try {
                $this->flutterwave($body, $headers);
                self::fail('accepted');
            } catch (WebhookRejected $e) {
                self::assertSame($reason, $e->reason);
            }
        }
        self::assertNull($this->flutterwave('{"event":"transfer.completed","data":{"tx_ref":"' . self::REF . '"}}'));
        $this->expectExceptionObject(new WebhookRejected('malformed'));
        $this->flutterwave('{not json');
    }

    public function testFlutterwaveRefundEventsNameTheOriginalTransaction(): void
    {
        foreach ([
            '{"event":"refund.completed","data":{"id":75923,"tx_id":9231836,"status":"completed"}}',
            '{"id":99025,"AmountRefunded":100,"status":"completed","TransactionId":9231836}',
        ] as $body) {
            $hint = $this->flutterwave($body);
            self::assertInstanceOf(RefundHint::class, $hint, $body);
            self::assertSame(self::TX, $hint->gatewayTransactionId);
            self::assertNull($hint->reference);
        }
    }

    public function testWithoutASecretASignedWebhookIsNotAnswered(): void
    {
        foreach ([[Gateway::Paystack, self::signed('{}')], [Gateway::Flutterwave, ['verif-hash' => self::HASH]]] as [$gateway, $headers]) {
            try {
                $this->webhooks([])->hint($gateway, '{}', $headers);
                self::fail('answered without a secret');
            } catch (GatewayUnavailable $e) {
                self::assertSame('credential_missing', $e->reason, 'WK-7: 503, so the gateway sends again');
            }
        }
    }
}
