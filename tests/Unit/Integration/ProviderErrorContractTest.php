<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Contracts\PaymentGateway;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServerChanger;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyChanger;
use PaxofiCloud\Application\Extensions\RegistrarChoice;
use PaxofiCloud\Application\Payments\CheckoutRequest;
use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Provisioning\Registration\DomainRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationLine;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
use PaxofiCloud\Application\Provisioning\Renewal\DomainRenewer;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\GatewayMode;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Integration\Payments\Flutterwave\FlutterwaveClient;
use PaxofiCloud\Integration\Payments\Paystack\PaystackClient;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;
use PaxofiCloud\Integration\Provider\Http\TransportFailure;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiClient;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiEnvironment;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiRegistrar;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotClient;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotEnvironment;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotRegistrar;
use PaxofiCloud\Integration\Registrar\Go54\Go54Client;
use PaxofiCloud\Integration\Registrar\Go54\Go54Registrar;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapClient;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapEnvironment;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapRegistrar;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipClient;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipRegistrar;
use PaxofiCloud\Tests\Support\BrokenProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What every registrar and gateway adapter must do when its provider is
 * broken (docs/engineering/PROVIDER-REGISTRY.md section 4). The same faults
 * go to each one; the adapters' own tests cover their own replies.
 */
final class ProviderErrorContractTest extends TestCase
{
    private const string LEAK = 'LEAKED provider text ada@example.test';
    private const string REFERENCE = 'PXC-01JB8Z5X3R2Q4M6N8P0S2T4V6W';
    /** The good answers a registrar gives before its one call that buys. */
    private const array BEFORE_BUYING = ['spaceship' => [['domain' => 'example.com', 'priceClass' => 'standard', 'prices' => []], ['contactId' => '1ZdMXpapqp9sle5dl8BlppTJXAzf5']]];

    /**
     * Name server and privacy changes that these two answer with any 2xx are done, whatever the body (PV-119,
     * PV-172, PV-207): they answer with an empty body. Nobody else may, and no other call may.
     */
    private const array ANY_2XX_IS_DONE = ['domainnameapi', 'spaceship'];

    /** @return array<string, ProviderResponse|TransportFailure> */
    private static function faults(): array
    {
        $reply = static fn (int $status, string $body): ProviderResponse => new ProviderResponse($status, ['Content-Type' => 'application/json'], $body);

        return [
            'timeout' => new TransportFailure(self::LEAK),
            'unauthorised' => $reply(401, json_encode(['message' => self::LEAK], JSON_THROW_ON_ERROR)),
            'rate limited' => $reply(429, json_encode(['message' => self::LEAK], JSON_THROW_ON_ERROR)),
            'server error' => $reply(500, json_encode(['message' => self::LEAK], JSON_THROW_ON_ERROR)),
            'bad gateway page' => $reply(502, '<html>' . self::LEAK . '</html>'),
            'unreadable success' => $reply(200, '<html>' . self::LEAK . '</html>'),
            'empty success' => $reply(200, ''),
        ];
    }

    /** @return iterable<string, array{string, string}> */
    public static function registrarFaults(): iterable
    {
        foreach (RegistrarChoice::REGISTERS as $registrar) {
            foreach (array_keys(self::faults()) as $fault) {
                yield $registrar . ', ' . $fault => [$registrar, $fault];
            }
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function gatewayFaults(): iterable
    {
        foreach (Gateway::cases() as $gateway) {
            foreach (array_keys(self::faults()) as $fault) {
                yield $gateway->value . ', ' . $fault => [$gateway->value, $fault];
            }
        }
    }

    /** A refund follows `failed`, so a broken provider may never produce it, nor a success (PV-8, PV-21, PV-22). */
    #[DataProvider('registrarFaults')]
    public function testABrokenRegistrarIsNeverASuccessOrARefusalOfARegistration(string $registrar, string $fault): void
    {
        $transport = new BrokenProviderTransport(self::faults()[$fault], self::BEFORE_BUYING[$registrar] ?? []);
        $outcome = self::registrar($registrar, $transport)->register(self::registration($registrar));

        self::assertNotSame([], $transport->calls);
        self::assertContains($outcome->result, [JobOutcome::RETRY, JobOutcome::NEEDS_STAFF]);
        self::assertStringNotContainsString('LEAKED', serialize($outcome));
        // The purchase may have gone through: the next attempt must read first.
        if (in_array($fault, ['timeout', 'server error', 'bad gateway page', 'unreadable success', 'empty success'], true) && $outcome->result === JobOutcome::RETRY) {
            self::assertTrue($outcome->uncertain, (string) $outcome->code);
        }
        if ($fault === 'timeout') {
            self::assertSame(JobOutcome::RETRY, $outcome->result);
        }
    }

    #[DataProvider('registrarFaults')]
    public function testABrokenRegistrarNeverConfirmsOrRefusesOtherWork(string $registrar, string $fault): void
    {
        $adapter = self::registrar($registrar, new BrokenProviderTransport(self::faults()[$fault]));
        $renewal = new RenewalRequest('example.com', 1, new \DateTimeImmutable('2027-01-10T00:00:00Z'));
        self::assertInstanceOf(DomainRenewer::class, $adapter);
        self::assertInstanceOf(DomainNameServerChanger::class, $adapter);
        $outcomes = [
            'find' => $adapter->find('example.com'),
            'renew' => $adapter->renew($renewal),
            'confirm' => $adapter->confirm($renewal),
            'name servers' => $adapter->changeNameServers('example.com', ['ns1.example.net', 'ns2.example.net']),
        ];
        if ($adapter instanceof DomainPrivacyChanger) {
            $outcomes['privacy'] = $adapter->changePrivacy('example.com', WhoisPrivacy::Private);
        }
        if (in_array($fault, ['unreadable success', 'empty success'], true) && in_array($registrar, self::ANY_2XX_IS_DONE, true)) {
            self::assertSame([JobOutcome::SUCCEEDED, JobOutcome::SUCCEEDED], [$outcomes['name servers']->result, ($outcomes['privacy'] ?? null)?->result]);
            unset($outcomes['name servers'], $outcomes['privacy']);
        }
        foreach ($outcomes as $call => $outcome) {
            self::assertContains($outcome->result, [JobOutcome::RETRY, JobOutcome::NEEDS_STAFF], $call . ': ' . $outcome->code);
            self::assertStringNotContainsString('LEAKED', serialize($outcome), $call);
        }
    }

    /** With the write guard closed no adapter sends a call that changes anything (DR-4). */
    public function testWithWritesOffNoRegistrarBuysOrRenews(): void
    {
        foreach (RegistrarChoice::REGISTERS as $registrar) {
            $transport = new BrokenProviderTransport(new TransportFailure('no'), self::BEFORE_BUYING[$registrar] ?? []);
            $outcome = self::registrar($registrar, $transport, writes: false)->register(self::registration($registrar));
            self::assertSame(JobOutcome::NEEDS_STAFF, $outcome->result, $registrar);
            self::assertSame([], array_filter($transport->calls, static fn (string $c): bool => !str_starts_with($c, 'GET ')), $registrar);
        }
    }

    /** A gateway call fails as a whole with a fixed reason; it never reports money (PY-7, PY-19). */
    #[DataProvider('gatewayFaults')]
    public function testABrokenGatewayNeverReportsMoneyAndGivesAFixedReason(string $gateway, string $fault): void
    {
        $adapter = self::gateway(Gateway::from($gateway), new BrokenProviderTransport(self::faults()[$fault]));
        $reference = PaymentReference::fromString(self::REFERENCE);
        $calls = [
            'initialise' => static fn () => $adapter->initialise(new CheckoutRequest($reference, new Money(500_000, Currency::NGN), 'ada@example.test', 'https://cloud-staging.paxofi.com/billing/return', 'PXC-2026-000001')),
            'verify' => static fn () => $adapter->verify($reference),
            'refundStatus' => static fn () => $adapter->refundStatus('3018284', Currency::NGN),
        ];
        foreach ($calls as $name => $call) {
            try {
                $call();
                self::fail($name . ' answered.');
            } catch (GatewayUnavailable $e) {
                self::assertContains($e->reason, GatewayUnavailable::REASONS, $name);
                self::assertStringNotContainsString('LEAKED', $e->getMessage(), $name);
            }
        }
    }

    private static function registration(string $registrar): RegistrationRequest
    {
        $registrant = Registrant::from(new RegistrationLine('o', 1, 'a', 'example.com', 1, 1, Currency::USD, $registrar, 'Ada Obi', 'Obi Ltd', '1 Road', 'Suite 2', 'Lagos', 'Lagos', '100001', 'NG', '+2348012345678', 'a@example.com'));
        self::assertNotNull($registrant);

        return new RegistrationRequest('example.com', 1, $registrant, ['ns1.example.net', 'ns2.example.net'], $registrar === 'go54' ? WhoisPrivacy::Public : WhoisPrivacy::Private);
    }

    private static function registrar(string $registrar, BrokenProviderTransport $transport, bool $writes = true): DomainRegistrar
    {
        $clock = new FixedClock(new \DateTimeImmutable('2026-12-28T09:00:00Z'));
        $guard = new RegistrarWriteGuard($writes, new AuditTrail(new InMemoryAuditLog(), $clock, new RecordingLogger()));
        // Fake keys assembled from parts, so no key-shaped literal sits in the repository.
        $key = str_repeat('fake', 8);
        $secret = json_encode(match ($registrar) {
            'domainnameapi' => ['reseller_id' => 'abc', 'api_key' => $key],
            'go54' => ['username' => 'reseller@example.test', 'api_key' => $key],
            'namecheap' => ['api_user' => 'paxofi', 'username' => 'paxofi', 'api_key' => $key, 'client_ip' => '8.8.4.4'],
            default => ['api_key' => $key, 'api_secret' => strrev($key)],
        }, JSON_THROW_ON_ERROR);
        $credentials = new StaticCredentialSource([$registrar . '-production' => $secret]);
        $id = $registrar . '-production';

        return match ($registrar) {
            'domainnameapi' => new DomainNameApiRegistrar(new DomainNameApiClient($transport, $credentials, $id, DomainNameApiEnvironment::Live, $guard)),
            'go54' => new Go54Registrar(new Go54Client($transport, $credentials, $id, $guard, $clock)),
            'namecheap' => new NamecheapRegistrar(new NamecheapClient($transport, $credentials, $id, NamecheapEnvironment::Live, $guard)),
            'dynadot' => new DynadotRegistrar(new DynadotClient($transport, $credentials, $id, DynadotEnvironment::Live, $guard, static function (int $ms): void {
            }, static fn (): string => '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b')),
            'spaceship' => new SpaceshipRegistrar(new SpaceshipClient($transport, $credentials, $id, $guard)),
            default => throw new \LogicException('Add ' . $registrar . ' to this test.'),
        };
    }

    private static function gateway(Gateway $gateway, BrokenProviderTransport $transport): PaymentGateway
    {
        $body = str_repeat('0a1b2c3d', $gateway === Gateway::Paystack ? 5 : 4);
        $credentials = new StaticCredentialSource([$gateway->value . '-staging' => json_encode(match ($gateway) {
            Gateway::Paystack => ['secret_key' => 'rk_test_' . $body, 'webhook_signing_secret' => 'whsec_' . $body],
            Gateway::Flutterwave => ['secret_key' => 'FLWSECK_TEST-' . $body . '-X', 'webhook_secret_hash' => str_repeat('hash', 8)],
        }, JSON_THROW_ON_ERROR)]);

        return match ($gateway) {
            Gateway::Paystack => new PaystackClient($transport, $credentials, 'paystack-staging', GatewayMode::Test, new FixedClock(new \DateTimeImmutable('2026-12-29T12:00:00Z'))),
            Gateway::Flutterwave => new FlutterwaveClient($transport, $credentials, 'flutterwave-staging', GatewayMode::Test),
        };
    }
}
