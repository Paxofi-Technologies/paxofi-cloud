<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Dynadot;

use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationLine;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotClient;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotEnvironment;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotRegistrar;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotSignature;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md §4.12, PV-85 to PV-91; PV-T57 to PV-T60. */
final class DynadotRegistrarTest extends TestCase
{
    private const string API_KEY = 'dy0a1b2c3d4e5f60718293a4b5c6d7e8f'; // gitleaks:allow (fake test key)
    private const string API_SECRET = 'dysecret-9f8e7d6c5b4a'; // gitleaks:allow (fake test secret)
    private const string REQUEST_ID = '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b';
    private const string REGISTER = '/domains/example.com/register';
    private const string INFO = '/domains/example.com';

    private FakeProviderTransport $transport;
    private StaticCredentialSource $credentials;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
        $this->credentials = new StaticCredentialSource(['dynadot-production' => json_encode(['api_key' => self::API_KEY, 'api_secret' => self::API_SECRET], JSON_THROW_ON_ERROR)]);
    }

    private function registrar(bool $writes = true): DynadotRegistrar
    {
        $guard = new RegistrarWriteGuard($writes, new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-13T09:00:00Z')), new RecordingLogger()));

        return new DynadotRegistrar(new DynadotClient($this->transport, $this->credentials, 'dynadot-production', DynadotEnvironment::Live, $guard, static function (int $ms): void {
            self::fail('a registration call never waits inside the call');
        }, static fn (): string => self::REQUEST_ID));
    }

    /** @param list<string> $nameServers */
    private static function request(?string $postcode = '100001', array $nameServers = [], ?string $company = 'Obi Ltd', WhoisPrivacy $privacy = WhoisPrivacy::Private): RegistrationRequest
    {
        $registrant = Registrant::from(new RegistrationLine('o', 1, 'a', 'example.com', 2, 1, Currency::USD, 'dynadot', 'Ada Obi', $company, '1 Road', 'Suite 2', 'Lagos', 'Lagos', $postcode, 'NG', '+2348012345678', 'a@example.com'));
        self::assertNotNull($registrant);

        return new RegistrationRequest('example.com', 2, $registrant, $nameServers, $privacy);
    }

    /** @return array<string, mixed> */
    private static function registered(string $domain = 'example.com'): array
    {
        return ['code' => 200, 'message' => 'Success', 'data' => ['domain_name' => $domain, 'expiration_date' => 1828000000000]];
    }

    /** @return array<string, mixed> */
    private static function info(string $domain = 'example.com', string $status = 'active'): array
    {
        return ['code' => 200, 'message' => 'Success', 'data' => ['domain_info' => ['domain_name' => $domain, 'expiration_date' => 1828000000000, 'status' => $status, 'locked' => true]]];
    }

    public function testPrivacyFollowsTheLineAndARefusedPrivacyStopsForStaff(): void
    {
        // PV-106: public sends `off`; `partial` is never used.
        $this->transport->expect('POST', self::REGISTER, 200, self::registered());
        $this->registrar()->register(self::request(privacy: WhoisPrivacy::Public));
        $json = $this->transport->sent[0]['request']->json;
        self::assertIsArray($json);
        self::assertIsArray($json['domain']);
        self::assertSame('off', $json['domain']['privacy']);

        // PV-107, PV-T67: a refused privacy request is never retried as public or refunded.
        $this->transport->expect('POST', self::REGISTER, 400, ['code' => 400, 'message' => 'The example.com is not allowed to set full privacy.']);
        $refused = $this->registrar()->register(self::request());
        self::assertSame([JobOutcome::NEEDS_STAFF, 'privacy_unavailable', false], [$refused->result, $refused->code, $refused->uncertain]);

        // The same text on a public line is an ordinary refusal.
        $this->transport->expect('POST', self::REGISTER, 400, ['code' => 400, 'message' => 'The example.com is not allowed to set full privacy.']);
        self::assertSame('registrar_refused', $this->registrar()->register(self::request(privacy: WhoisPrivacy::Public))->code);
    }

    public function testARegistrationSendsTheContactsSignedAndNoPremiumOrCoupon(): void
    {
        $this->transport->expect('POST', self::REGISTER, 200, self::registered());

        $outcome = $this->registrar()->register(self::request(nameServers: ['ns1.example.net', 'ns2.example.net']));

        self::assertSame([JobOutcome::SUCCEEDED, null], [$outcome->result, $outcome->providerRef], 'PV-89: Dynadot returns no domain ID');
        $sent = $this->transport->sent[0];
        $request = $sent['request'];
        self::assertSame('https://api.dynadot.com/restful/v2', $sent['baseUrl']);
        self::assertSame([], $request->query);
        self::assertSame([self::API_KEY, 'dynadot-production'], [$sent['secret'], $sent['credentialId']], 'DY-3: the key is the bearer token');
        $contact = [
            'name' => 'Ada Obi', 'email' => 'a@example.com', 'phone_cc' => '234', 'phone_number' => '8012345678',
            'address1' => '1 Road', 'city' => 'Lagos', 'state' => 'Lagos', 'zip' => '100001', 'country' => 'NG',
            'organization' => 'Obi Ltd', 'address2' => 'Suite 2',
        ];
        self::assertSame([
            'domain' => [
                'duration' => 2,
                'registrant_contact' => $contact,
                'admin_contact' => $contact,
                'tech_contact' => $contact,
                'billing_contact' => $contact,
                'name_server_list' => ['ns1.example.net', 'ns2.example.net'],
                'privacy' => 'full',
            ],
            'currency' => 'usd',
            'register_premium' => false,
        ], $request->json, 'PV-87, PV-T58: no coupon, customer id, auth code or premium');

        // PV-86, PV-T60: the signature covers the exact body that is sent.
        $body = (string) $request->encodedJson();
        self::assertSame(self::REQUEST_ID, $request->headers['X-Request-ID']);
        self::assertSame(DynadotSignature::compute(self::API_KEY, self::API_SECRET, '/restful/v2' . self::REGISTER, self::REQUEST_ID, $body), $request->headers['X-Signature']);
        self::assertStringNotContainsString(self::API_SECRET, $body . print_r($request, true));
        self::assertStringNotContainsString(self::API_KEY, $body . print_r($request, true));
    }

    public function testNoNameServersOrCompanyAreLeftOut(): void
    {
        $this->transport->expect('POST', self::REGISTER, 200, self::registered());
        $this->registrar()->register(self::request(company: null));

        $json = $this->transport->sent[0]['request']->json ?? [];
        $domain = is_array($json['domain'] ?? null) ? $json['domain'] : [];
        self::assertArrayNotHasKey('name_server_list', $domain, 'Dynadot applies its own default (PV-18)');
        self::assertIsArray($domain['registrant_contact'] ?? null);
        self::assertArrayNotHasKey('organization', $domain['registrant_contact']);
    }

    public function testAMissingPostcodeNeedsStaffWithoutAnyCall(): void
    {
        $outcome = $this->registrar()->register(self::request(postcode: null));

        self::assertSame([JobOutcome::NEEDS_STAFF, 'postcode_missing'], [$outcome->result, $outcome->code]);
        self::assertSame([], $this->transport->sent);
    }

    /** @return iterable<string, array{int, array<string, mixed>|string, string, string, bool}> */
    public static function replies(): iterable
    {
        yield 'another domain' => [200, self::registered('other.com'), JobOutcome::RETRY, 'registration_unconfirmed', true];
        yield 'ok without data' => [200, ['code' => 200], JobOutcome::RETRY, 'registration_unconfirmed', true];
        yield 'unreadable' => [200, 'not json', JobOutcome::RETRY, 'reply_unreadable', true];
        yield 'body code wins over 200' => [200, ['code' => 409, 'message' => 'x'], JobOutcome::RETRY, 'registrar_error', true];
        yield 'bad request' => [400, ['code' => 400, 'message' => 'x'], JobOutcome::FAILED, 'registrar_refused', false];
        yield 'bad request in a 200' => [200, ['code' => 400, 'message' => 'x'], JobOutcome::FAILED, 'registrar_refused', false];
        yield 'unauthorised' => [401, '', JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false];
        yield 'forbidden' => [403, ['code' => 403], JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false];
        yield 'no account' => [404, ['code' => 404], JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false];
        yield 'redirect' => [302, '', JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false];
        yield 'no funds' => [402, ['code' => 402, 'message' => 'Insufficient funds.'], JobOutcome::NEEDS_STAFF, 'registrar_balance_low', false];
        yield 'conflict may be ours' => [409, ['code' => 409], JobOutcome::RETRY, 'registrar_error', true];
        yield 'rate limited' => [429, ['code' => 429], JobOutcome::RETRY, 'rate_limited', false];
        yield 'order created, investigating' => [500, ['code' => 500], JobOutcome::RETRY, 'registrar_error', true];
        yield 'registry busy' => [503, '', JobOutcome::RETRY, 'registrar_error', true];
        yield 'accepted' => [202, ['code' => 202], JobOutcome::RETRY, 'registrar_error', true];
    }

    /** PV-89, PV-90, PV-T57, PV-T59: only published refusals are certain; 409 and 5xx may have been bought.
     *
     * @param array<string, mixed>|string $body
     */
    #[DataProvider('replies')]
    public function testRepliesAreClassified(int $status, array|string $body, string $result, string $code, bool $uncertain): void
    {
        if (is_array($body)) {
            $this->transport->expect('POST', self::REGISTER, $status, $body);
        } else {
            $this->transport->expectRaw('POST', self::REGISTER, $status, $body);
        }

        $outcome = $this->registrar()->register(self::request());

        self::assertSame([$result, $code, $uncertain], [$outcome->result, $outcome->code, $outcome->uncertain]);
        self::assertCount(1, $this->transport->sent, 'a registration is sent once');
    }

    public function testATimeoutIsUncertainAndWritesOffNeedStaff(): void
    {
        $this->transport->expectFailure('POST', self::REGISTER);
        $timeout = $this->registrar()->register(self::request());
        self::assertSame([JobOutcome::RETRY, 'transport', true], [$timeout->result, $timeout->code, $timeout->uncertain]);

        $off = $this->registrar(writes: false)->register(self::request());
        self::assertSame([JobOutcome::NEEDS_STAFF, 'writes_disabled'], [$off->result, $off->code]);
        self::assertCount(1, $this->transport->sent, 'nothing sent with writes off');
    }

    public function testAMissingOrBrokenCredentialNeedsStaff(): void
    {
        $this->credentials = new StaticCredentialSource([]);
        self::assertSame('credential_missing', $this->registrar()->register(self::request())->code);
        self::assertSame('credential_missing', $this->registrar()->find('example.com')->code);

        $this->credentials = new StaticCredentialSource(['dynadot-production' => '{"api_key":"short"}']);
        self::assertSame([JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'], [$this->registrar()->register(self::request())->result, $this->registrar()->register(self::request())->code]);
        self::assertSame([], $this->transport->sent);
    }

    /** @return iterable<string, array{int, array<string, mixed>|string, string, string}> */
    public static function lookups(): iterable
    {
        yield 'ours' => [200, self::info(), JobOutcome::SUCCEEDED, ''];
        yield 'not active' => [200, self::info(status: 'expired'), JobOutcome::RETRY, 'registration_unconfirmed'];
        yield 'another domain' => [200, self::info('other.com'), JobOutcome::RETRY, 'registration_unconfirmed'];
        yield 'error in a 200' => [200, ['code' => 404, 'message' => 'x'], JobOutcome::RETRY, 'registration_unconfirmed'];
        yield 'not in our account' => [404, ['code' => 404], JobOutcome::RETRY, 'registration_unconfirmed'];
        yield 'unreadable' => [200, '{"code":', JobOutcome::RETRY, 'registration_unconfirmed'];
        yield 'unauthorised' => [401, '', JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'];
        yield 'forbidden in a 200' => [200, ['code' => 403], JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'];
        yield 'server error' => [500, '', JobOutcome::RETRY, 'registration_unconfirmed'];
    }

    /** PV-91, PV-T59: the domain is ours only when the name matches and it is active.
     *
     * @param array<string, mixed>|string $body
     */
    #[DataProvider('lookups')]
    public function testOnlyAnActiveDomainInOurAccountConfirmsTheRegistration(int $status, array|string $body, string $result, string $code): void
    {
        if (is_array($body)) {
            $this->transport->expect('GET', self::INFO, $status, $body);
        } else {
            $this->transport->expectRaw('GET', self::INFO, $status, $body);
        }

        $outcome = $this->registrar()->find('example.com');

        self::assertSame([$result, $code], [$outcome->result, $outcome->code ?? '']);
        if ($result !== JobOutcome::SUCCEEDED) {
            self::assertTrue($outcome->result === JobOutcome::NEEDS_STAFF || $outcome->uncertain);
        }
        $request = $this->transport->sent[0]['request'];
        self::assertNull($request->json);
        self::assertSame(DynadotSignature::compute(self::API_KEY, self::API_SECRET, '/restful/v2' . self::INFO, self::REQUEST_ID), $request->headers['X-Signature']);
    }

    public function testFindIsAReadThatWorksWithWritesOff(): void
    {
        $this->transport->expect('GET', self::INFO, 200, self::info());

        self::assertSame(JobOutcome::SUCCEEDED, $this->registrar(writes: false)->find('example.com')->result);
    }

    public function testATimedOutLookupStaysUncertain(): void
    {
        $this->transport->expectFailure('GET', self::INFO);
        $outcome = $this->registrar()->find('example.com');

        self::assertSame([JobOutcome::RETRY, 'registration_unconfirmed', true], [$outcome->result, $outcome->code, $outcome->uncertain]);
    }

    public function testItIsTheRealDynadotAdapter(): void
    {
        self::assertSame(['dynadot', false], [$this->registrar()->provider(), $this->registrar()->simulated()]);
    }
}
