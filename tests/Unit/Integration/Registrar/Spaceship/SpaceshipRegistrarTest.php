<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Spaceship;

use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationLine;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipClient;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipRegistrar;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md §4.13, PV-93 to PV-100; PV-T62 to PV-T65. */
final class SpaceshipRegistrarTest extends TestCase
{
    private const string API_KEY = 'ssk0a1b2c3d4e5f60718293a4b5c6d7e8'; // gitleaks:allow (fake test key)
    private const string API_SECRET = 'sss9f8e7d6c5b4a39281706f5e4d3c2b1'; // gitleaks:allow (fake test secret)
    private const string CONTACT_ID = '1ZdMXpapqp9sle5dl8BlppTJXAzf5';
    private const string PRICING = '/domains/example.com/pricing';
    private const string CONTACTS = '/contacts';
    private const string DOMAIN = '/domains/example.com';

    private FakeProviderTransport $transport;
    private StaticCredentialSource $credentials;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
        $this->credentials = new StaticCredentialSource(['spaceship-production' => json_encode(['api_key' => self::API_KEY, 'api_secret' => self::API_SECRET], JSON_THROW_ON_ERROR)]);
    }

    private function registrar(bool $writes = true): SpaceshipRegistrar
    {
        $guard = new RegistrarWriteGuard($writes, new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-13T09:00:00Z')), new RecordingLogger()));

        return new SpaceshipRegistrar(new SpaceshipClient($this->transport, $this->credentials, 'spaceship-production', $guard));
    }

    private static function request(?string $postcode = '100001', ?string $company = 'Obi Ltd', WhoisPrivacy $privacy = WhoisPrivacy::Private): RegistrationRequest
    {
        $registrant = Registrant::from(new RegistrationLine('o', 1, 'a', 'example.com', 2, 1, Currency::USD, 'spaceship', 'Ada Obi', $company, '1 Road', 'Suite 2', 'Lagos', 'Lagos', $postcode, 'NG', '+2348012345678', 'a@example.com'));
        self::assertNotNull($registrant);

        return new RegistrationRequest('example.com', 2, $registrant, ['ns1.example.net', 'ns2.example.net'], $privacy);
    }

    private function standardAndContact(): FakeProviderTransport
    {
        return $this->transport
            ->expect('GET', self::PRICING, 200, ['domain' => 'example.com', 'priceClass' => 'standard', 'prices' => []])
            ->expect('PUT', self::CONTACTS, 200, ['contactId' => self::CONTACT_ID]);
    }

    /** @return array<string, mixed> */
    private static function info(string $name = 'example.com', string $status = 'registered'): array
    {
        return ['name' => $name, 'unicodeName' => $name, 'isPremium' => false, 'lifecycleStatus' => $status, 'eppStatuses' => [], 'suspensions' => []];
    }

    public function testARegistrationChecksThePriceSavesOneContactAndAsksForPrivacy(): void
    {
        $this->standardAndContact()->expectRaw('POST', self::DOMAIN, 202, '', ['spaceship-async-operationid' => 'abc123']);

        $outcome = $this->registrar()->register(self::request());

        self::assertSame([JobOutcome::RETRY, 'registration_pending', true], [$outcome->result, $outcome->code, $outcome->uncertain], 'PV-97: accepted is not finished');
        self::assertSame(['GET ' . self::PRICING, 'PUT ' . self::CONTACTS, 'POST ' . self::DOMAIN], $this->transport->calls());
        self::assertSame([
            'firstName' => 'Ada', 'lastName' => 'Obi', 'email' => 'a@example.com', 'address1' => '1 Road', 'city' => 'Lagos',
            'stateProvince' => 'Lagos', 'postalCode' => '100001', 'country' => 'NG', 'phone' => '+234.8012345678',
            'organization' => 'Obi Ltd', 'address2' => 'Suite 2',
        ], $this->transport->sent[1]['request']->json, 'PV-95');
        self::assertSame([
            'autoRenew' => false,
            'years' => 2,
            'privacyProtection' => ['level' => 'high', 'userConsent' => false],
            'contacts' => ['registrant' => self::CONTACT_ID, 'admin' => self::CONTACT_ID, 'tech' => self::CONTACT_ID, 'billing' => self::CONTACT_ID],
        ], $this->transport->sent[2]['request']->json, 'PV-96, PV-100, PV-T65: no add-ons, no consent claimed');
        foreach ($this->transport->sent as $sent) {
            self::assertSame('https://spaceship.dev/api/v1', $sent['baseUrl']);
            self::assertSame([], $sent['request']->query);
            self::assertSame(['X-API-Key' => self::API_KEY], $sent['request']->headers, 'SP-2: the key in its header');
            self::assertSame(self::API_SECRET, $sent['secret'], 'SP-2: the secret as the endpoint credential');
        }
    }

    public function testAMissingPostcodeNeedsStaffWithoutAnyCall(): void
    {
        $outcome = $this->registrar()->register(self::request(postcode: null));

        self::assertSame([JobOutcome::NEEDS_STAFF, 'postcode_missing'], [$outcome->result, $outcome->code]);
        self::assertSame([], $this->transport->sent);
    }

    /** @return iterable<string, array{int, array<string, mixed>|null, string, string}> */
    public static function pricing(): iterable
    {
        yield 'premium' => [200, ['domain' => 'example.com', 'priceClass' => 'premium'], JobOutcome::NEEDS_STAFF, 'premium_name'];
        yield 'a new class' => [200, ['domain' => 'example.com', 'priceClass' => 'platinum'], JobOutcome::NEEDS_STAFF, 'premium_name'];
        yield 'no class' => [200, ['domain' => 'example.com'], JobOutcome::NEEDS_STAFF, 'premium_name'];
        yield 'another domain' => [200, ['domain' => 'other.com', 'priceClass' => 'standard'], JobOutcome::RETRY, 'registrar_error'];
        yield 'unauthorised' => [401, null, JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'];
        yield 'forbidden scope' => [403, null, JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'];
        yield 'rate limited' => [429, null, JobOutcome::RETRY, 'rate_limited'];
        yield 'not supported' => [404, null, JobOutcome::RETRY, 'registrar_error'];
        yield 'server error' => [500, null, JobOutcome::RETRY, 'registrar_error'];
    }

    /** PV-94, PV-T62: only a standard price class lets the registration go on; nothing here is uncertain.
     *
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('pricing')]
    public function testOnlyAStandardPriceClassGoesOn(int $status, ?array $body, string $result, string $code): void
    {
        $this->transport->expect('GET', self::PRICING, $status, $body);

        $outcome = $this->registrar()->register(self::request());

        self::assertSame([$result, $code, false], [$outcome->result, $outcome->code, $outcome->uncertain]);
        self::assertCount(1, $this->transport->sent, 'no write after the price check stops');
    }

    /** @return iterable<string, array{int, array<string, mixed>|null, string, string}> */
    public static function contacts(): iterable
    {
        yield 'details refused' => [422, ['detail' => 'x', 'data' => []], JobOutcome::NEEDS_STAFF, 'registrant_invalid'];
        yield 'bad request' => [400, ['detail' => 'x'], JobOutcome::NEEDS_STAFF, 'registrant_invalid'];
        yield 'no contact scope' => [403, null, JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'];
        yield 'rate limited' => [429, null, JobOutcome::RETRY, 'rate_limited'];
        yield 'server error' => [500, null, JobOutcome::RETRY, 'registrar_error'];
        yield 'odd contact id' => [200, ['contactId' => 'short'], JobOutcome::RETRY, 'registrar_error'];
    }

    /** PV-95: a contact costs nothing, so a failed save is never uncertain and nothing is registered.
     *
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('contacts')]
    public function testAContactThatIsNotSavedStopsBeforeRegistering(int $status, ?array $body, string $result, string $code): void
    {
        $this->transport->expect('GET', self::PRICING, 200, ['domain' => 'example.com', 'priceClass' => 'standard'])
            ->expect('PUT', self::CONTACTS, $status, $body);

        $outcome = $this->registrar()->register(self::request());

        self::assertSame([$result, $code, false], [$outcome->result, $outcome->code, $outcome->uncertain]);
        self::assertCount(2, $this->transport->sent);
    }

    /** @return iterable<string, array{int, string, string, bool}> */
    public static function registrations(): iterable
    {
        yield 'refused' => [422, JobOutcome::FAILED, 'registrar_refused', false];
        yield 'bad request' => [400, JobOutcome::FAILED, 'registrar_refused', false];
        yield 'not found' => [404, JobOutcome::FAILED, 'registrar_refused', false];
        yield 'no billing scope' => [403, JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false];
        yield 'rate limited' => [429, JobOutcome::RETRY, 'rate_limited', false];
        yield 'server error' => [500, JobOutcome::RETRY, 'registrar_error', true];
        yield 'an unexpected 200' => [200, JobOutcome::RETRY, 'registrar_error', true];
    }

    /** PV-97, PV-T63: only an immediate 4xx is a certain refusal; anything else may still create the domain. */
    #[DataProvider('registrations')]
    public function testRegistrationRepliesAreClassified(int $status, string $result, string $code, bool $uncertain): void
    {
        $this->standardAndContact()->expect('POST', self::DOMAIN, $status, ['detail' => 'text we never keep']);

        $outcome = $this->registrar()->register(self::request());

        self::assertSame([$result, $code, $uncertain], [$outcome->result, $outcome->code, $outcome->uncertain]);
    }

    public function testPublicClaimsConsentOnlyWhenTheLineIsPublicAndARefusedPrivacyStopsForStaff(): void
    {
        // PV-106, PV-111: public only because the customer's consent is stored on the line.
        $this->standardAndContact()->expect('POST', self::DOMAIN, 202);
        $this->registrar()->register(self::request(privacy: WhoisPrivacy::Public));
        $json = $this->transport->sent[2]['request']->json;
        self::assertIsArray($json);
        self::assertSame(['level' => 'public', 'userConsent' => true], $json['privacyProtection']);

        // PV-107: a refused privacy level stops for staff, never retried as public.
        $this->transport->sent = [];
        $this->standardAndContact()->expect('POST', self::DOMAIN, 422, ['detail' => 'Privacy protection level high is not supported for this TLD']);
        $refused = $this->registrar()->register(self::request());
        self::assertSame([JobOutcome::NEEDS_STAFF, 'privacy_unavailable', false], [$refused->result, $refused->code, $refused->uncertain]);
    }

    public function testATimeoutOnlyAfterTheRegisterCallIsUncertain(): void
    {
        $this->transport->expectFailure('GET', self::PRICING);
        $early = $this->registrar()->register(self::request());
        self::assertSame([JobOutcome::RETRY, 'transport', false], [$early->result, $early->code, $early->uncertain]);

        $this->standardAndContact()->expectFailure('POST', self::DOMAIN);
        $late = $this->registrar()->register(self::request());
        self::assertSame([JobOutcome::RETRY, 'transport', true], [$late->result, $late->code, $late->uncertain]);
    }

    public function testWritesOffStopAtTheContactAfterTheReadOnlyPriceCheck(): void
    {
        $this->transport->expect('GET', self::PRICING, 200, ['domain' => 'example.com', 'priceClass' => 'standard']);

        $outcome = $this->registrar(writes: false)->register(self::request());

        self::assertSame([JobOutcome::NEEDS_STAFF, 'writes_disabled'], [$outcome->result, $outcome->code]);
        self::assertSame(['GET ' . self::PRICING], $this->transport->calls());
    }

    public function testAMissingOrBrokenCredentialNeedsStaff(): void
    {
        $this->credentials = new StaticCredentialSource([]);
        self::assertSame('credential_missing', $this->registrar()->register(self::request())->code);
        self::assertSame('credential_missing', $this->registrar()->find('example.com')->code);

        $this->credentials = new StaticCredentialSource(['spaceship-production' => '{"api_key":"short"}']);
        self::assertSame('registrar_unauthorised', $this->registrar()->register(self::request())->code);
        self::assertSame([], $this->transport->sent);
    }

    /** @return iterable<string, array{int, array<string, mixed>|null, string, string}> */
    public static function lookups(): iterable
    {
        yield 'registered' => [200, self::info(), JobOutcome::SUCCEEDED, ''];
        yield 'still creating' => [200, self::info(status: 'creating'), JobOutcome::RETRY, 'registration_pending'];
        yield 'expired' => [200, self::info(status: 'grace1'), JobOutcome::RETRY, 'registration_unconfirmed'];
        yield 'another domain' => [200, self::info('other.com'), JobOutcome::RETRY, 'registration_unconfirmed'];
        yield 'not ours' => [404, ['detail' => 'x'], JobOutcome::RETRY, 'registration_unconfirmed'];
        yield 'rate limited' => [429, null, JobOutcome::RETRY, 'registration_unconfirmed'];
        yield 'unauthorised' => [401, null, JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'];
        yield 'server error' => [500, null, JobOutcome::RETRY, 'registration_unconfirmed'];
    }

    /** PV-98, PV-T63, PV-T64: ours only when the name matches and it is registered.
     *
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('lookups')]
    public function testOnlyARegisteredDomainConfirmsTheRegistration(int $status, ?array $body, string $result, string $code): void
    {
        $this->transport->expect('GET', self::DOMAIN, $status, $body);

        $outcome = $this->registrar()->find('example.com');

        self::assertSame([$result, $code], [$outcome->result, $outcome->code ?? '']);
        if ($result !== JobOutcome::SUCCEEDED) {
            self::assertTrue($outcome->result === JobOutcome::NEEDS_STAFF || $outcome->uncertain);
        }
    }

    public function testFindIsAReadThatWorksWithWritesOff(): void
    {
        $this->transport->expect('GET', self::DOMAIN, 200, self::info());

        self::assertSame(JobOutcome::SUCCEEDED, $this->registrar(writes: false)->find('example.com')->result);
    }

    public function testItIsTheRealSpaceshipAdapter(): void
    {
        self::assertSame(['spaceship', false], [$this->registrar()->provider(), $this->registrar()->simulated()]);
    }
}
