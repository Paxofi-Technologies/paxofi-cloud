<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Payments;

use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Application\Payments\Transfers\TransferAccountRequest;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Payments\GatewayMode;
use PaxofiCloud\Integration\Payments\Paystack\PaystackTransferAccounts;
use PaxofiCloud\Integration\Payments\Paystack\PaystackWebhook;
use PaxofiCloud\Application\Payments\TransferHint;
use PaxofiCloud\Application\Payments\WebhookHint;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\TestCase;

/**
 * THREAT-MODEL-PAYMENTS.md §21: BT-2 to BT-5, PT-105, PT-107. Bodies follow
 * the shapes in Paystack's Customers, Dedicated Virtual Accounts and
 * Transactions reference.
 */
final class PaystackTransferAccountsTest extends TestCase
{
    /** Fake key body; keys are assembled from parts so no key-shaped literal sits in the repository (push protection). */
    private const string BODY = '0a1b2c3d' . '0a1b2c3d' . '0a1b2c3d' . '0a1b2c3d' . '0a1b2c3d';
    private const string TEST_KEY = 'rk_test_' . self::BODY;
    private const string LIVE_KEY = 'rk_live_' . self::BODY;
    private const string CODE = 'CUS_kpb3qj71u1m0rw8';

    private FakeProviderTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
    }

    private function accounts(GatewayMode $mode = GatewayMode::Test): PaystackTransferAccounts
    {
        $key = $mode === GatewayMode::Live ? self::LIVE_KEY : self::TEST_KEY;
        $credentials = new StaticCredentialSource(['paystack-staging' => json_encode(['secret_key' => $key, 'webhook_signing_secret' => 'whsec_' . self::BODY], JSON_THROW_ON_ERROR)]);

        return new PaystackTransferAccounts($this->transport, $credentials, 'paystack-staging', $mode);
    }

    private static function request(): TransferAccountRequest
    {
        return new TransferAccountRequest('ada@example.test', 'Ada', 'Obi', '+2348012345678');
    }

    /** @return array<string, mixed> */
    private static function account(string $code = self::CODE, string $number = '9930000902'): array
    {
        return ['status' => true, 'message' => 'NUBAN successfully created', 'data' => [
            'bank' => ['name' => 'Test Bank', 'id' => 20, 'slug' => 'test-bank'],
            'account_name' => 'PAXOFICLOUD/ADA OBI', 'account_number' => $number, 'assigned' => true, 'currency' => 'NGN',
            'metadata' => null, 'active' => true, 'id' => 253,
            'customer' => ['id' => 100110, 'first_name' => 'Ada', 'last_name' => 'Obi', 'email' => 'ada@example.test', 'customer_code' => $code, 'phone' => '+2348012345678'],
        ]];
    }

    public function testOpeningSendsOnlyTheFourFieldsAndUsesTheTestBankInTestMode(): void
    {
        $this->transport->expect('POST', '/customer', 200, ['status' => true, 'data' => ['customer_code' => self::CODE, 'email' => 'ada@example.test']]);
        $this->transport->expect('POST', '/dedicated_account', 200, self::account());

        $issued = $this->accounts()->openAccount(self::request());

        self::assertSame(['email' => 'ada@example.test', 'first_name' => 'Ada', 'last_name' => 'Obi', 'phone' => '+2348012345678'], $this->transport->sent[0]['request']->json);
        self::assertSame(['customer' => self::CODE, 'first_name' => 'Ada', 'last_name' => 'Obi', 'phone' => '+2348012345678', 'preferred_bank' => 'test-bank'], $this->transport->sent[1]['request']->json);
        self::assertSame(self::TEST_KEY, $this->transport->sent[0]['secret']);
        self::assertSame([self::CODE, '253', '9930000902', 'PAXOFICLOUD/ADA OBI', 'Test Bank'], [$issued->customerCode, $issued->gatewayAccountId, $issued->accountNumber, $issued->accountName, $issued->bankName]);
    }

    public function testLiveModeLeavesTheBankToPaystack(): void
    {
        $this->transport->expect('POST', '/customer', 200, ['status' => true, 'data' => ['customer_code' => self::CODE]]);
        $this->transport->expect('POST', '/dedicated_account', 200, self::account());

        $this->accounts(GatewayMode::Live)->openAccount(self::request());

        self::assertArrayNotHasKey('preferred_bank', (array) $this->transport->sent[1]['request']->json);
    }

    public function testARefusalAMissingPermissionAndAnAccountForSomeoneElseAreEachTheirOwnFailure(): void
    {
        $this->transport->expect('POST', '/customer', 400, ['status' => false, 'message' => 'Dedicated NUBAN not available for this business']);
        $this->assertFails('rejected');

        $this->transport->expectRaw('POST', '/customer', 403, '{"status":false,"message":"This restricted key is not permitted to perform this action"}');
        $this->assertFails('permission_missing');

        $this->transport->expect('POST', '/customer', 200, ['status' => true, 'data' => ['customer_code' => self::CODE]]);
        $this->transport->expect('POST', '/dedicated_account', 200, self::account('CUS_someoneelse1'));
        $this->assertFails('malformed');

        $this->transport->expect('POST', '/customer', 200, ['status' => true, 'data' => ['customer_code' => 'not a code']]);
        $this->assertFails('malformed');

        $this->transport->expect('POST', '/customer', 200, ['status' => true, 'data' => ['customer_code' => self::CODE]]);
        $this->transport->expect('POST', '/dedicated_account', 200, self::account(number: '12345'));
        $this->assertFails('malformed');
    }

    private function assertFails(string $reason): void
    {
        try {
            $this->accounts()->openAccount(self::request());
            self::fail('opened');
        } catch (GatewayUnavailable $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    public function testVerifyReadsTheTransferAndNothingAboutTheSender(): void
    {
        $this->transport->expect('GET', '/transaction/verify/T123456789abc', 200, ['status' => true, 'data' => [
            'id' => 4099260516, 'domain' => 'test', 'status' => 'success', 'reference' => 'T123456789abc', 'amount' => 2_500_000, 'currency' => 'NGN',
            'channel' => 'dedicated_nuban', 'fees' => 11_750, 'paid_at' => '2027-01-01T10:00:00.000Z',
            'authorization' => ['channel' => 'dedicated_nuban', 'sender_name' => 'ADA OBI', 'sender_bank' => 'Some Bank', 'sender_bank_account_number' => 'XXXXXX4321', 'receiver_bank_account_number' => '9930000902', 'receiver_bank' => 'Test Bank'],
            'customer' => ['customer_code' => self::CODE, 'email' => 'ada@example.test'],
        ]]);

        $found = $this->accounts()->verifyTransfer('T123456789abc');

        self::assertSame(PaymentOutcome::Succeeded, $found->outcome);
        self::assertSame(2_500_000, $found->amount?->minorUnits);
        self::assertSame(Currency::NGN, $found->amount->currency);
        self::assertSame(['4099260516', 'dedicated_nuban', self::CODE, '9930000902', 11_750], [$found->gatewayTransactionId, $found->channel, $found->customerCode, $found->receivingAccount, $found->fee?->minorUnits]);
        // PT-107, BT-15: nothing of the sender survives the adapter.
        self::assertStringNotContainsString('ADA OBI', serialize($found));
        self::assertStringNotContainsString('4321', serialize($found));
    }

    public function testATestPaymentIsNeverMoneyInProductionAndAnUnknownOneIsNotFound(): void
    {
        $this->transport->expect('GET', '/transaction/verify/T1', 200, ['status' => true, 'data' => ['id' => 1, 'domain' => 'test', 'status' => 'success', 'reference' => 'T1', 'amount' => 100, 'currency' => 'NGN']]);
        try {
            $this->accounts(GatewayMode::Live)->verifyTransfer('T1');
            self::fail('a test payment was read in live mode');
        } catch (GatewayUnavailable $e) {
            self::assertSame('key_mode_mismatch', $e->reason);
        }

        $this->transport->expect('GET', '/transaction/verify/T2', 404, ['status' => false, 'message' => 'Transaction reference not found']);
        self::assertSame(PaymentOutcome::NotFound, $this->accounts()->verifyTransfer('T2')->outcome);
    }

    public function testOurOwnReferencesAndOddTextAreNotTransferReferences(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->accounts()->verifyTransfer('PXC-01JB8Z5X3R2Q4M6N8P0S2T4V6W');
    }

    public function testOnlyACompletedTransferWithPaystacksOwnReferenceIsATransferHint(): void
    {
        $event = static fn (string $reference, ?string $channel): array => ['event' => 'charge.success', 'data' => ['reference' => $reference, 'authorization' => $channel === null ? [] : ['channel' => $channel]]];

        self::assertInstanceOf(TransferHint::class, PaystackWebhook::hint($event('T123456789abc', 'dedicated_nuban')));
        self::assertInstanceOf(WebhookHint::class, PaystackWebhook::hint($event('PXC-01JB8Z5X3R2Q4M6N8P0S2T4V6W', 'card')));
        self::assertNull(PaystackWebhook::hint($event('T123456789abc', 'card')));
        self::assertNull(PaystackWebhook::hint($event('T123456789abc', null)));
        self::assertNull(PaystackWebhook::hint($event('bad reference!', 'dedicated_nuban')));
    }

    public function testABillingNameIsSplitWithoutInventingAnything(): void
    {
        self::assertSame(['Ada', 'Obi'], TransferAccountRequest::split('Ada Obi'));
        self::assertSame(['Ada Chioma', 'Obi'], TransferAccountRequest::split('  Ada  Chioma Obi '));
        self::assertSame(['Paxofi', 'Paxofi'], TransferAccountRequest::split('Paxofi'));
    }
}
