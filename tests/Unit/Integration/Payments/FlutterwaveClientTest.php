<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Payments;

use PaxofiCloud\Application\Payments\ListedPayment;
use PaxofiCloud\Application\Payments\CheckoutRequest;
use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\GatewayMode;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Integration\Payments\Flutterwave\FlutterwaveClient;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\TestCase;

/**
 * THREAT-MODEL-PAYMENTS.md §2 (Flutterwave v3 facts), PY-1, PY-4, PY-7 /
 * PT-03, PT-09. Response bodies follow the shapes in Flutterwave's v3 docs.
 */
final class FlutterwaveClientTest extends TestCase
{
    private const string HASH = 'fake-webhook-hash-0123456789abcdef0123';
    private const string REF = 'PXC-01JB8Z5X3R2Q4M6N8P0S2T4V6W';

    private const string TEST_KEY = 'FLWSECK_TEST-' . self::BODY . '-X';
    private const string LIVE_KEY = 'FLWSECK-' . self::BODY . '-X';
    /** Fake key body; keys are assembled from parts so no key-shaped literal sits in the repository (push protection). */
    private const string BODY = '0a1b2c3d' . '0a1b2c3d' . '0a1b2c3d' . '0a1b2c3d';

    private FakeProviderTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
    }

    private function client(string $key = self::TEST_KEY, GatewayMode $mode = GatewayMode::Test, ?string $stored = null): FlutterwaveClient
    {
        $credentials = new StaticCredentialSource(['flutterwave-staging' => $stored ?? json_encode(['secret_key' => $key, 'webhook_secret_hash' => self::HASH], JSON_THROW_ON_ERROR)]);

        return new FlutterwaveClient($this->transport, $credentials, 'flutterwave-staging', $mode);
    }

    private static function reference(): PaymentReference
    {
        return PaymentReference::fromString(self::REF);
    }

    public function testInitialiseSendsMajorUnitsAsExactTextAndReturnsTheHostedLink(): void
    {
        $this->transport->expect('POST', '/payments', 200, ['status' => 'success', 'message' => 'Hosted Link', 'data' => ['link' => 'https://checkout.flutterwave.com/v3/hosted/pay/f524c1196ffda5556341']]);

        $checkout = $this->client()->initialise(new CheckoutRequest(self::reference(), new Money(2_550, Currency::USD), 'ada@example.test', 'https://cloud-staging.paxofi.com/billing/return', 'PXC-2026-000002'));

        $sent = $this->transport->sent[0];
        self::assertSame('https://api.flutterwave.com/v3', $sent['baseUrl']);
        self::assertSame(self::TEST_KEY, $sent['secret']);
        self::assertSame('25.50', $sent['request']->json['amount'] ?? null);
        self::assertSame(['tx_ref' => self::REF, 'currency' => 'USD', 'redirect_url' => 'https://cloud-staging.paxofi.com/billing/return', 'customer' => ['email' => 'ada@example.test']],
            array_intersect_key($sent['request']->json ?? [], ['tx_ref' => 1, 'currency' => 1, 'redirect_url' => 1, 'customer' => 1]));
        self::assertSame('https://checkout.flutterwave.com/v3/hosted/pay/f524c1196ffda5556341', $checkout->url);
    }

    public function testRefusedOrForeignLinksFail(): void
    {
        $this->transport->expect('POST', '/payments', 200, ['status' => 'success', 'data' => ['link' => 'https://flutterwave.evil.example/pay']]);
        $this->transport->expect('POST', '/payments', 400, ['status' => 'error', 'message' => 'Invalid currency']);
        foreach (['unexpected_checkout_url', 'rejected'] as $reason) {
            try {
                $this->client()->initialise(new CheckoutRequest(self::reference(), new Money(100, Currency::USD), 'ada@example.test', 'https://cloud-staging.paxofi.com/r', 'PXC-2026-000002'));
                self::fail('accepted');
            } catch (GatewayUnavailable $e) {
                self::assertSame($reason, $e->reason);
            }
        }
    }

    /** PT-38: the checkout host list follows the key mode. */
    public function testCheckoutHostsFollowTheKeyMode(): void
    {
        /** @var list<array{GatewayMode, string, string, bool}> $cases */
        $cases = [
            [GatewayMode::Test, self::TEST_KEY, 'https://checkout-v2.dev-flutterwave.com/v3/hosted/pay/abc', true],
            [GatewayMode::Test, self::TEST_KEY, 'https://checkout-testing.flutterwave.com/v3/hosted/pay/abc', true],
            [GatewayMode::Test, self::TEST_KEY, 'https://checkout.flutterwave.com/v3/hosted/pay/abc', true],
            [GatewayMode::Live, self::LIVE_KEY, 'https://checkout.flutterwave.com/v3/hosted/pay/abc', true],
            [GatewayMode::Live, self::LIVE_KEY, 'https://checkout-v2.dev-flutterwave.com/v3/hosted/pay/abc', false],
            [GatewayMode::Live, self::LIVE_KEY, 'https://checkout-testing.flutterwave.com/v3/hosted/pay/abc', false],
        ];
        foreach ($cases as [$mode, $key, $link, $accepted]) {
            $this->transport->expect('POST', '/payments', 200, ['status' => 'success', 'data' => ['link' => $link]]);
            try {
                $checkout = $this->client($key, $mode)->initialise(new CheckoutRequest(self::reference(), new Money(100, Currency::NGN), 'ada@example.test', 'https://cloud-staging.paxofi.com/r', 'PXC-2026-000002'));
                self::assertTrue($accepted, $mode->value . ' accepted ' . $link);
                self::assertSame($link, $checkout->url);
            } catch (GatewayUnavailable $e) {
                self::assertFalse($accepted, $mode->value . ' refused ' . $link);
                self::assertSame('unexpected_checkout_url', $e->reason);
            }
        }
    }

    public function testARefusedLinkCarriesOnlyItsHost(): void
    {
        $this->transport->expect('POST', '/payments', 200, ['status' => 'success', 'data' => ['link' => 'https://checkout-v9.dev-flutterwave.com/v3/hosted/pay/secret-token?x=1#y']]);
        try {
            $this->client()->initialise(new CheckoutRequest(self::reference(), new Money(100, Currency::USD), 'ada@example.test', 'https://cloud-staging.paxofi.com/r', 'PXC-2026-000002'));
            self::fail('accepted');
        } catch (GatewayUnavailable $e) {
            self::assertSame('unexpected_checkout_url', $e->reason);
            self::assertSame('checkout-v9.dev-flutterwave.com', $e->host);
            self::assertStringNotContainsString('secret-token', $e->getMessage());
        }
    }

    public function testKeyModeAndCredentialShapeAreCheckedBeforeEveryCall(): void
    {
        $cases = [
            [$this->client(self::LIVE_KEY), 'key_mode_mismatch'],
            [$this->client(self::TEST_KEY, GatewayMode::Live), 'key_mode_mismatch'],
            [$this->client(stored: json_encode(['secret_key' => self::TEST_KEY], JSON_THROW_ON_ERROR)), 'credential_invalid'],
            [$this->client(stored: json_encode(['secret_key' => self::TEST_KEY, 'webhook_secret_hash' => 'short'], JSON_THROW_ON_ERROR)), 'credential_invalid'],
        ];
        foreach ($cases as [$client, $reason]) {
            try {
                $client->verify(self::reference());
                self::fail('accepted');
            } catch (GatewayUnavailable $e) {
                self::assertSame($reason, $e->reason);
            }
        }
        self::assertSame([], $this->transport->sent);
    }

    public function testVerifyByReferenceReadsDecimalAmountsWithoutFloats(): void
    {
        $this->transport->expectRaw('GET', '/transactions/verify_by_reference', 200, '{"status":"success","message":"Transaction fetched successfully","data":{
            "id":288200108,"tx_ref":"' . self::REF . '","flw_ref":"FLW-MOCK-1","amount":17737.5,"currency":"NGN","charged_amount":17737.5,
            "app_fee":248.32,"status":"successful","created_at":"2026-10-26T09:20:29.000Z"}}');

        $v = $this->client()->verify(self::reference());

        self::assertSame(['tx_ref' => self::REF], $this->transport->sent[0]['request']->query);
        self::assertSame(PaymentOutcome::Succeeded, $v->outcome);
        self::assertSame(1_773_750, $v->amount?->minorUnits);
        self::assertSame(Currency::NGN, $v->amount->currency);
        self::assertSame(24_832, $v->fee?->minorUnits);
        self::assertSame('288200108', $v->gatewayTransactionId);
    }

    public function testOnlySuccessfulIsSuccessAndOddAnswersAreRefused(): void
    {
        foreach (['failed' => PaymentOutcome::Failed, 'cancelled' => PaymentOutcome::Failed, 'pending' => PaymentOutcome::Pending, 'new_state' => PaymentOutcome::Pending] as $status => $outcome) {
            $this->transport->expectRaw('GET', '/transactions/verify_by_reference', 200, '{"status":"success","data":{"id":1,"tx_ref":"' . self::REF . '","amount":100,"currency":"NGN","status":"' . $status . '"}}');
            self::assertSame($outcome, $this->client()->verify(self::reference())->outcome, $status);
        }
        foreach ([
            '{"status":"success","data":{"id":1,"tx_ref":"PXC-01JB8Z5X3R2Q4M6N8P0S2T4V6X","amount":100,"currency":"NGN","status":"successful"}}',
            '{"status":"success","data":{"id":1,"tx_ref":"' . self::REF . '","amount":100.005,"currency":"NGN","status":"successful"}}',
            '{"status":"success","data":{"id":1,"tx_ref":"' . self::REF . '","amount":100,"currency":"GHS","status":"successful"}}',
        ] as $body) {
            $this->transport->expectRaw('GET', '/transactions/verify_by_reference', 200, $body);
            try {
                $this->client()->verify(self::reference());
                self::fail('accepted ' . $body);
            } catch (GatewayUnavailable $e) {
                self::assertSame('malformed', $e->reason);
            }
        }
        $this->transport->expectRaw('GET', '/transactions/verify_by_reference', 400, '{"status":"error","message":"No transaction was found"}');
        self::assertSame(PaymentOutcome::NotFound, $this->client()->verify(self::reference())->outcome);
    }

    /** THREAT-MODEL-RECONCILIATION.md RC-2, RC-T3. */
    public function testTheListOfSuccessfulPayments(): void
    {
        $row = ['id' => 288200108, 'tx_ref' => self::REF, 'status' => 'successful', 'amount' => 25.5, 'currency' => 'USD', 'customer' => ['email' => 'SECRET@example.test']];
        $this->transport->expect('GET', '/transactions', 200, ['status' => 'success', 'data' => [$row, ['id' => 9, 'currency' => 'KES', 'tx_ref' => 'shop'] + $row]], ['from' => '2027-01-10', 'to' => '2027-01-15', 'status' => 'successful', 'page' => 1]);
        $from = new \DateTimeImmutable('2027-01-11T01:00:00Z');
        $to = new \DateTimeImmutable('2027-01-14T01:00:00Z');

        $payments = $this->client()->successfulPayments($from, $to, 1);
        self::assertEquals([new ListedPayment('288200108', self::REF, new Money(2_550, Currency::USD)), new ListedPayment('9', 'shop', null)], $payments);
        self::assertStringNotContainsString('SECRET', serialize($payments));

        foreach ([['status' => 'error', 'data' => []], ['status' => 'success', 'data' => null], ['status' => 'success', 'data' => [['status' => 'failed'] + $row]], ['status' => 'success', 'data' => [['amount' => 'x'] + $row]]] as $answer) {
            $this->transport->expect('GET', '/transactions', 200, $answer);
            try {
                $this->client()->successfulPayments($from, $to, 1);
                self::fail('A malformed list was accepted.');
            } catch (GatewayUnavailable $e) {
                self::assertSame('malformed', $e->reason);
            }
        }
    }
}
