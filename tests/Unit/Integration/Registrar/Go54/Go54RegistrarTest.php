<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Go54;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Registrar\Go54\Go54Client;
use PaxofiCloud\Integration\Registrar\Go54\Go54Registrar;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PaxofiCloud\Tests\Unit\Integration\Registrar\DomainNameApi\DomainNameApiRegistrarTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-21, PV-24, PV-57 to PV-59 for go54; PV-T14, PV-T15, PV-T36, PV-T37. */
final class Go54RegistrarTest extends TestCase
{
    // Built at runtime so the secret scanner never sees a key-shaped literal (fake value, see SECURITY-GATES.md).
    private const array KEY_PARTS = ['test', 'api', 'key', '0123456789'];
    private const string SYNC = '/domains/example.com/sync';

    private FakeProviderTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
    }

    private function registrar(bool $writes = true): Go54Registrar
    {
        $clock = new FixedClock(new \DateTimeImmutable('2026-12-11T09:00:00Z'));
        $credentials = new StaticCredentialSource(['go54-production' => json_encode(['username' => 'reseller@example.test', 'api_key' => implode('-', self::KEY_PARTS)], JSON_THROW_ON_ERROR)]);
        $guard = new RegistrarWriteGuard($writes, new AuditTrail(new InMemoryAuditLog(), $clock, new RecordingLogger()));

        return new Go54Registrar(new Go54Client($this->transport, $credentials, 'go54-production', $guard, $clock));
    }

    /** @param list<string> $nameServers */
    private static function request(array $nameServers = []): RegistrationRequest
    {
        $r = DomainNameApiRegistrarTest::request();

        return new RegistrationRequest($r->domain, 1, $r->registrant, $nameServers);
    }

    public function testAnAcceptedRegistrationIsConfirmedByALookup(): void
    {
        $this->transport
            ->expectRaw('POST', '/order/domains/register', 200, '{"result":"success"}', ['Content-Type' => 'text/html'])
            ->expectRaw('POST', self::SYNC, 200, '{"expirydate":"2027-12-11","active":true,"expired":false}', ['Content-Type' => 'text/html']);

        $outcome = $this->registrar()->register(self::request(['ns1.example.net', 'ns2.example.net']));

        self::assertSame(JobOutcome::SUCCEEDED, $outcome->result);
        $form = $this->transport->sent[0]['request']->form;
        self::assertIsArray($form);
        self::assertSame('example.com', $form['domain']);
        self::assertSame('1', $form['regperiod']);
        self::assertSame('YTowOnt9', $form['domainfields']);
        self::assertSame(serialize([]), base64_decode($form['domainfields']), 'an empty PHP array, as the module sends it');
        self::assertSame('ns2.example.net', $form['nameservers[ns2]']);
        foreach (['registrant', 'tech', 'billing', 'admin'] as $role) {
            // PV-59: every documented contact, each the customer's own.
            self::assertSame('Ada', $form['contacts[' . $role . '][firstname]']);
            self::assertSame($form['contacts[' . $role . '][firstname]'] . ' ' . $form['contacts[' . $role . '][lastname]'], $form['contacts[' . $role . '][fullname]']);
            self::assertSame($form['contacts[' . $role . '][postcode]'], $form['contacts[' . $role . '][zipcode]']);
            self::assertSame('+234.8012345678', $form['contacts[' . $role . '][phonenumber]']);
            self::assertSame('NG', $form['contacts[' . $role . '][country]']);
        }
        self::assertSame(['domain' => 'example.com'], $this->transport->sent[1]['request']->form, 'the sync names only the domain');
        self::assertSame('0', $form['addons[idprotection]']);
        self::assertNull($this->transport->sent[0]['request']->json);
    }

    public function testNoNameServersAreSentForGo54sDefault(): void
    {
        $this->transport->expectRaw('POST', '/order/domains/register', 200, '{"error":"Domain not available"}');
        $this->registrar()->register(self::request());

        $form = $this->transport->sent[0]['request']->form;
        self::assertIsArray($form);
        self::assertArrayNotHasKey('nameservers[ns1]', $form);
    }

    public function testAnAcceptedReplyThatTheLookupCannotConfirmIsUncertain(): void
    {
        $this->transport
            ->expectRaw('POST', '/order/domains/register', 200, '{"result":"success"}')
            ->expectRaw('POST', self::SYNC, 200, '{"error":"Domain not found"}');

        $outcome = $this->registrar()->register(self::request());

        self::assertSame([JobOutcome::RETRY, 'registration_unconfirmed', true], [$outcome->result, $outcome->code, $outcome->uncertain]);
    }

    /** @return iterable<string, array{int, string, string, string, bool}> */
    public static function replies(): iterable
    {
        yield 'error in a 200' => [200, '{"error":"Insufficient credit"}', JobOutcome::FAILED, 'registrar_refused', false];
        yield 'error in a 400' => [400, '{"error":"Invalid domain"}', JobOutcome::FAILED, 'registrar_refused', false];
        yield 'unauthorised' => [401, '', JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false];
        yield 'rate limited' => [429, '', JobOutcome::RETRY, 'rate_limited', false];
        yield 'server error' => [500, '{"error":"oops"}', JobOutcome::RETRY, 'registrar_error', true];
        yield 'html' => [200, '<html>Fatal error</html>', JobOutcome::RETRY, 'reply_unreadable', true];
        yield 'a 400 without an error field' => [400, '', JobOutcome::RETRY, 'registrar_error', true];
    }

    #[DataProvider('replies')]
    public function testRepliesAreClassified(int $status, string $body, string $result, string $code, bool $uncertain): void
    {
        $this->transport->expectRaw('POST', '/order/domains/register', $status, $body);

        $outcome = $this->registrar()->register(self::request());

        self::assertSame([$result, $code, $uncertain], [$outcome->result, $outcome->code, $outcome->uncertain]);
        $this->transport->assertScriptConsumed();
    }

    public function testATimeoutIsUncertainAndWritesOffNeedStaff(): void
    {
        $this->transport->expectFailure('POST', '/order/domains/register');
        self::assertTrue($this->registrar()->register(self::request())->uncertain);
        self::assertSame('writes_disabled', $this->registrar(writes: false)->register(self::request())->code);
        self::assertCount(1, $this->transport->sent);
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function syncReplies(): iterable
    {
        yield 'active' => [200, '{"active":true}', JobOutcome::SUCCEEDED];
        yield 'active as 1' => [200, '{"active":1,"expired":false}', JobOutcome::SUCCEEDED];
        yield 'expiry date only' => [200, '{"expirydate":"2027-12-11"}', JobOutcome::SUCCEEDED];
        yield 'expiry with time' => [200, '{"expirydate":"2027-12-11 10:00:00","active":false}', JobOutcome::SUCCEEDED];
        yield 'error' => [200, '{"error":"Domain not found","active":true}', JobOutcome::RETRY];
        yield 'not active, no date' => [200, '{"active":false}', JobOutcome::RETRY];
        yield 'active as text false' => [200, '{"active":"false"}', JobOutcome::RETRY];
        yield 'not a date' => [200, '{"expirydate":"0000-00-00"}', JobOutcome::RETRY];
        yield 'impossible date' => [200, '{"expirydate":"2027-02-30"}', JobOutcome::RETRY];
        yield 'empty object' => [200, '{}', JobOutcome::RETRY];
        yield 'list' => [200, '[true]', JobOutcome::RETRY];
        yield 'html' => [200, '<html>ok</html>', JobOutcome::RETRY];
        yield 'server error' => [500, '{"active":true}', JobOutcome::RETRY];
        yield 'unauthorised' => [403, '', JobOutcome::NEEDS_STAFF];
    }

    #[DataProvider('syncReplies')]
    public function testOnlyAClearSyncReplyConfirmsTheDomain(int $status, string $body, string $result): void
    {
        // PV-58, PV-T36: anything unclear stays uncertain and is never success.
        $this->transport->expectRaw('POST', self::SYNC, $status, $body);

        self::assertSame($result, $this->registrar()->find('example.com')->result);
    }

    public function testFindIsAReadThatWorksWithWritesOff(): void
    {
        $this->transport->expectFailure('POST', self::SYNC);
        self::assertSame('registration_unconfirmed', $this->registrar()->find('example.com')->code);

        $this->transport->expectRaw('POST', self::SYNC, 200, '{"active":true}');
        self::assertSame(JobOutcome::SUCCEEDED, $this->registrar(writes: false)->find('example.com')->result);
    }
}
