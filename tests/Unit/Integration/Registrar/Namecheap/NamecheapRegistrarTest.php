<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Namecheap;

use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationLine;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapClient;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapEnvironment;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapRegistrar;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md §4.11, PV-77 to PV-83; PV-T52 to PV-T55. */
final class NamecheapRegistrarTest extends TestCase
{
    private const string API_KEY = 'nc0a1b2c3d4e5f60718293a4b5c6d7e8f'; // gitleaks:allow (fake test key)

    private FakeProviderTransport $transport;
    private StaticCredentialSource $credentials;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
        $this->credentials = new StaticCredentialSource(['namecheap-production' => json_encode([
            'api_user' => 'paxofi', 'username' => 'paxofi', 'api_key' => self::API_KEY, 'client_ip' => '8.8.4.4',
        ], JSON_THROW_ON_ERROR)]);
    }

    private function registrar(bool $writes = true): NamecheapRegistrar
    {
        $guard = new RegistrarWriteGuard($writes, new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-13T09:00:00Z')), new RecordingLogger()));

        return new NamecheapRegistrar(new NamecheapClient($this->transport, $this->credentials, 'namecheap-production', NamecheapEnvironment::Live, $guard));
    }

    /** @param list<string> $nameServers */
    private static function request(?string $postcode = '100001', array $nameServers = [], WhoisPrivacy $privacy = WhoisPrivacy::Private): RegistrationRequest
    {
        $registrant = Registrant::from(new RegistrationLine('o', 1, 'a', 'example.com', 1, 1, Currency::USD, 'namecheap', 'Ada Obi', 'Obi Ltd', '1 Road', 'Suite 2', 'Lagos', 'Lagos', $postcode, 'NG', '+2348012345678', 'a@example.com'));
        self::assertNotNull($registrant);

        return new RegistrationRequest('example.com', 1, $registrant, $nameServers, $privacy);
    }

    private static function ok(string $result): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><ApiResponse Status="OK" xmlns="http://api.namecheap.com/xml.response"><Errors /><CommandResponse>'
            . $result . '</CommandResponse></ApiResponse>';
    }

    private static function error(string $number): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><ApiResponse Status="ERROR" xmlns="http://api.namecheap.com/xml.response"><Errors><Error Number="'
            . $number . '">Some text we never read</Error></Errors></ApiResponse>';
    }

    private static function created(string $domain = 'example.com', string $registered = 'true'): string
    {
        return self::ok('<DomainCreateResult Domain="' . $domain . '" Registered="' . $registered . '" ChargedAmount="9.0600" DomainID="9007" OrderID="196074" TransactionID="380716" />');
    }

    private static function info(string $domain = 'example.com', string $owner = 'true'): string
    {
        return self::ok('<DomainGetInfoResult Status="Ok" ID="9007" DomainName="' . $domain . '" OwnerName="paxofi" IsOwner="' . $owner . '" IsPremium="false"><DomainDetails><CreatedDate>12/13/2026</CreatedDate></DomainDetails></DomainGetInfoResult>');
    }

    public function testPublicAddsTheFreeSubscriptionSwitchedOff(): void
    {
        // PV-106, PV-136: the customer chose public at checkout, with consent; the subscription is added but left off.
        $this->transport->expectRaw('POST', '/xml.response', 200, self::created());

        $this->registrar()->register(self::request(privacy: WhoisPrivacy::Public));

        $form = $this->transport->sent[0]['request']->form ?? [];
        self::assertSame(['yes', 'no'], [$form['AddFreeWhoisguard'] ?? null, $form['WGEnabled'] ?? null]);
    }

    public function testARegistrationSendsTheContactsAndNoPremiumParameters(): void
    {
        $this->transport->expectRaw('POST', '/xml.response', 200, self::created());

        $outcome = $this->registrar()->register(self::request(nameServers: ['ns1.example.net', 'ns2.example.net']));

        self::assertSame([JobOutcome::SUCCEEDED, '9007'], [$outcome->result, $outcome->providerRef]);
        $sent = $this->transport->sent[0];
        $form = $sent['request']->form ?? [];
        self::assertSame('https://api.namecheap.com', $sent['baseUrl']);
        self::assertSame([], $sent['request']->query, 'nothing travels in the URL (NC-3)');
        self::assertSame(self::API_KEY, $form['ApiKey'] ?? null);
        self::assertSame('namecheap.domains.create', $form['Command'] ?? null);
        self::assertSame(['example.com', '1', 'yes', 'yes', 'ns1.example.net,ns2.example.net'], [$form['DomainName'] ?? null, $form['Years'] ?? null, $form['AddFreeWhoisguard'] ?? null, $form['WGEnabled'] ?? null, $form['Nameservers'] ?? null]);
        foreach (['Registrant', 'Tech', 'Admin', 'AuxBilling'] as $block) {
            self::assertSame(
                ['Ada', 'Obi', 'Obi Ltd', '1 Road', 'Suite 2', 'Lagos', 'Lagos', '100001', 'NG', '+234.8012345678', 'a@example.com'],
                [$form[$block . 'FirstName'] ?? null, $form[$block . 'LastName'] ?? null, $form[$block . 'OrganizationName'] ?? null, $form[$block . 'Address1'] ?? null, $form[$block . 'Address2'] ?? null, $form[$block . 'City'] ?? null, $form[$block . 'StateProvince'] ?? null, $form[$block . 'PostalCode'] ?? null, $form[$block . 'Country'] ?? null, $form[$block . 'Phone'] ?? null, $form[$block . 'EmailAddress'] ?? null],
                $block,
            );
        }
        foreach (['IsPremiumDomain', 'PremiumPrice', 'EapFee', 'PromotionCode'] as $never) {
            self::assertArrayNotHasKey($never, $form, 'PV-78, PV-T53');
        }
        self::assertStringNotContainsString(self::API_KEY, print_r($sent['request'], true), 'PV-T55: the form is redacted in debug output');
    }

    public function testNoNameServersMeansNamecheapsDefault(): void
    {
        $this->transport->expectRaw('POST', '/xml.response', 200, self::created());
        $this->registrar()->register(self::request());

        self::assertArrayNotHasKey('Nameservers', $this->transport->sent[0]['request']->form ?? []);
    }

    public function testAMissingPostcodeNeedsStaffWithoutAnyCall(): void
    {
        $outcome = $this->registrar()->register(self::request(postcode: null));

        self::assertSame([JobOutcome::NEEDS_STAFF, 'postcode_missing'], [$outcome->result, $outcome->code]);
        self::assertSame([], $this->transport->sent);
    }

    /** @return iterable<string, array{int, string, string, string, bool}> */
    public static function replies(): iterable
    {
        yield 'another domain' => [200, self::created('other.com'), JobOutcome::RETRY, 'registration_unconfirmed', true];
        yield 'not real time' => [200, self::created(registered: 'false'), JobOutcome::RETRY, 'registration_unconfirmed', true];
        yield 'ok without result' => [200, self::ok(''), JobOutcome::RETRY, 'registration_unconfirmed', true];
        yield 'credential error' => [200, self::error('1011102'), JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false];
        yield 'ip not whitelisted' => [200, self::error('1011150'), JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false];
        yield 'any other error' => [200, self::error('2033409'), JobOutcome::RETRY, 'registrar_error', true];
        yield 'error without a number' => [200, '<?xml version="1.0"?><ApiResponse Status="ERROR"><Errors /></ApiResponse>', JobOutcome::RETRY, 'registrar_error', true];
        yield 'unreadable' => [200, 'not xml', JobOutcome::RETRY, 'reply_unreadable', true];
        yield 'doctype' => [200, '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e "x">]><ApiResponse Status="OK"/>', JobOutcome::RETRY, 'reply_unreadable', true];
        yield 'unauthorised' => [401, '', JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false];
        yield 'redirect' => [302, '', JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false];
        yield 'rate limited' => [429, '', JobOutcome::RETRY, 'rate_limited', false];
        yield 'server error' => [502, '', JobOutcome::RETRY, 'registrar_error', true];
    }

    /** PV-80, PV-81, PV-T52, PV-T54: only a clear credential refusal is certain; anything unnamed may have been bought. */
    #[DataProvider('replies')]
    public function testRepliesAreClassified(int $status, string $body, string $result, string $code, bool $uncertain): void
    {
        $this->transport->expectRaw('POST', '/xml.response', $status, $body);

        $outcome = $this->registrar()->register(self::request());

        self::assertSame([$result, $code, $uncertain], [$outcome->result, $outcome->code, $outcome->uncertain]);
    }

    public function testATimeoutIsUncertainAndWritesOffNeedStaff(): void
    {
        $this->transport->expectFailure('POST', '/xml.response');
        $timeout = $this->registrar()->register(self::request());
        self::assertSame([JobOutcome::RETRY, 'transport', true], [$timeout->result, $timeout->code, $timeout->uncertain]);

        $off = $this->registrar(writes: false)->register(self::request());
        self::assertSame([JobOutcome::NEEDS_STAFF, 'writes_disabled'], [$off->result, $off->code]);
        self::assertCount(1, $this->transport->sent, 'nothing sent with writes off');
    }

    public function testAMissingCredentialNeedsStaff(): void
    {
        $this->credentials = new StaticCredentialSource([]);

        self::assertSame('credential_missing', $this->registrar()->register(self::request())->code);
        self::assertSame('credential_missing', $this->registrar()->find('example.com')->code);
        self::assertSame([], $this->transport->sent);
    }

    /** @return iterable<string, array{int, string, string, string}> */
    public static function lookups(): iterable
    {
        yield 'ours' => [200, self::info(), JobOutcome::SUCCEEDED, ''];
        yield 'not the owner' => [200, self::info(owner: 'false'), JobOutcome::RETRY, 'registration_unconfirmed'];
        yield 'another domain' => [200, self::info('other.com'), JobOutcome::RETRY, 'registration_unconfirmed'];
        yield 'not found' => [200, self::error('2019166'), JobOutcome::RETRY, 'registration_unconfirmed'];
        yield 'unreadable' => [200, '<ApiResponse', JobOutcome::RETRY, 'registration_unconfirmed'];
        yield 'credential error' => [200, self::error('1011102'), JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'];
        yield 'forbidden' => [403, '', JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'];
        yield 'server error' => [500, '', JobOutcome::RETRY, 'registration_unconfirmed'];
    }

    /** PV-82, PV-T54: the domain is ours only when the name matches and IsOwner is true. */
    #[DataProvider('lookups')]
    public function testOnlyAClearOwnerLookupConfirmsTheDomain(int $status, string $body, string $result, string $code): void
    {
        $this->transport->expectRaw('POST', '/xml.response', $status, $body);

        $outcome = $this->registrar()->find('example.com');

        self::assertSame([$result, $code], [$outcome->result, $outcome->code ?? '']);
        if ($result === JobOutcome::SUCCEEDED) {
            self::assertSame('9007', $outcome->providerRef);
        } else {
            self::assertTrue($outcome->result === JobOutcome::NEEDS_STAFF || $outcome->uncertain);
        }
    }

    public function testFindIsAReadThatWorksWithWritesOff(): void
    {
        $this->transport->expectRaw('POST', '/xml.response', 200, self::info());

        self::assertSame(JobOutcome::SUCCEEDED, $this->registrar(writes: false)->find('example.com')->result);
        self::assertSame('namecheap.domains.getInfo', $this->transport->sent[0]['request']->form['Command'] ?? null);
        self::assertSame('example.com', $this->transport->sent[0]['request']->form['DomainName'] ?? null);
    }
}
