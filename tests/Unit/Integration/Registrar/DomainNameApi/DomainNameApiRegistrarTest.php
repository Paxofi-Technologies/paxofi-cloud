<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\DomainNameApi;

use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationLine;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiClient;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiEnvironment;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiRegistrar;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-21 for DomainNameAPI; PV-T14. */
final class DomainNameApiRegistrarTest extends TestCase
{
    private FakeProviderTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
    }

    private function registrar(bool $writes = true, bool $credential = true): DomainNameApiRegistrar
    {
        $guard = new RegistrarWriteGuard($writes, new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-11T09:00:00Z')), new RecordingLogger()));
        $credentials = new StaticCredentialSource($credential ? ['domainnameapi-production' => '{"reseller_id":"abc","api_key":"abcdefgh12"}'] : []);

        return new DomainNameApiRegistrar(new DomainNameApiClient($this->transport, $credentials, 'domainnameapi-production', DomainNameApiEnvironment::Live, $guard));
    }

    public static function request(WhoisPrivacy $privacy = WhoisPrivacy::Private): RegistrationRequest
    {
        $registrant = Registrant::from(new RegistrationLine('o', 1, 'a', 'example.com', 1, 1, Currency::USD, 'domainnameapi', 'Ada Obi', 'Obi Ltd', '1 Road', 'Suite 2', 'Lagos', 'Lagos', null, 'NG', '+2348012345678', 'a@example.com'));
        self::assertNotNull($registrant);

        return new RegistrationRequest('example.com', 1, $registrant, [], $privacy);
    }

    public function testASuccessfulRegistrationSendsTheContactsAndKeepsTheId(): void
    {
        $this->transport->expect('POST', '/domains/register-with-contacts', 200, ['id' => 98765, 'domainName' => 'example.com', 'status' => 'Active']);

        $outcome = $this->registrar()->register(self::request());

        self::assertSame([JobOutcome::SUCCEEDED, '98765'], [$outcome->result, $outcome->providerRef]);
        $body = $this->transport->sent[0]['request']->json;
        self::assertIsArray($body);
        self::assertSame('example.com', $body['domainName']);
        self::assertSame(1, $body['period']);
        self::assertSame(DomainNameApiRegistrar::DEFAULT_NAME_SERVERS, $body['nameServers']);
        self::assertTrue($body['isLocked']);
        self::assertTrue($body['privacyEnabled'], 'PV-106: private by default');
        self::assertEquals(new \stdClass(), $body['tldAttributes']);
        self::assertIsArray($body['contacts']);
        self::assertSame(['Registrant', 'Admin', 'Tech', 'Billing'], array_column($body['contacts'], 'contactType'));
        $c = $body['contacts'][0];
        self::assertIsArray($c);
        self::assertSame(['Ada', 'Obi', 'Obi Ltd', 'a@example.com', '1 Road Suite 2', 'NG', '234', '8012345678', ''], [$c['firstName'], $c['lastName'], $c['companyName'], $c['eMail'], $c['address'], $c['country'], $c['phoneCountryCode'], $c['phone'], $c['postalCode']]);
    }

    public function testPublicSendsPrivacyOff(): void
    {
        $this->transport->expect('POST', '/domains/register-with-contacts', 200, ['id' => 98765, 'domainName' => 'example.com', 'status' => 'Active']);

        $this->registrar()->register(self::request(WhoisPrivacy::Public));

        $body = $this->transport->sent[0]['request']->json;
        self::assertIsArray($body);
        self::assertFalse($body['privacyEnabled'], 'PV-106: the customer chose public, with consent');
    }

    /** @return iterable<string, array{int, string, string, string}> */
    public static function replies(): iterable
    {
        yield 'refused in a 200' => [200, '{"success":false,"message":"Domain is not available"}', JobOutcome::FAILED, 'registrar_refused'];
        yield 'validation' => [400, '{"message":"Validation failed"}', JobOutcome::FAILED, 'registrar_refused'];
        yield 'conflict' => [409, '', JobOutcome::FAILED, 'registrar_refused'];
        yield 'unauthorised' => [401, '', JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'];
        yield 'redirect' => [302, '', JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'];
        yield 'rate limited' => [429, '', JobOutcome::RETRY, 'rate_limited'];
        yield 'server error' => [502, '', JobOutcome::RETRY, 'registrar_error'];
        yield 'unreadable 200' => [200, '<html>ok</html>', JobOutcome::RETRY, 'reply_unreadable'];
        yield 'another domain' => [200, '{"id":1,"domainName":"other.com"}', JobOutcome::RETRY, 'reply_unreadable'];
    }

    #[DataProvider('replies')]
    public function testRepliesAreClassified(int $status, string $body, string $result, string $code): void
    {
        $this->transport->expectRaw('POST', '/domains/register-with-contacts', $status, $body);

        $outcome = $this->registrar()->register(self::request());

        self::assertSame([$result, $code], [$outcome->result, $outcome->code]);
        // Unclear replies are uncertain, never a refusal (PV-T14).
        self::assertSame(in_array($code, ['registrar_error', 'reply_unreadable'], true), $outcome->uncertain);
    }

    public function testATimeoutIsUncertainAndWritesOffOrNoCredentialNeedStaff(): void
    {
        $this->transport->expectFailure('POST', '/domains/register-with-contacts');
        $timeout = $this->registrar()->register(self::request());
        self::assertSame([JobOutcome::RETRY, 'transport', true], [$timeout->result, $timeout->code, $timeout->uncertain]);

        self::assertSame('writes_disabled', $this->registrar(writes: false)->register(self::request())->code);
        self::assertSame('credential_missing', $this->registrar(credential: false)->register(self::request())->code);
        self::assertCount(1, $this->transport->sent);
    }

    public function testFindSucceedsOnlyForTheSameDomain(): void
    {
        $this->transport
            ->expect('GET', '/domains/info', 200, ['id' => 5, 'domainName' => 'Example.com'], ['DomainName' => 'example.com'])
            ->expect('GET', '/domains/info', 404, ['success' => false])
            ->expect('GET', '/domains/info', 200, ['domainName' => 'other.com'])
            ->expect('GET', '/domains/info', 403);

        $registrar = $this->registrar();
        $found = $registrar->find('example.com');
        self::assertSame([JobOutcome::SUCCEEDED, '5'], [$found->result, $found->providerRef]);
        $codes = [];
        for ($i = 0; $i < 3; $i++) {
            $codes[] = $registrar->find('example.com')->code;
        }
        self::assertSame(['registration_unconfirmed', 'registration_unconfirmed', 'registrar_unauthorised'], $codes);
    }
}
