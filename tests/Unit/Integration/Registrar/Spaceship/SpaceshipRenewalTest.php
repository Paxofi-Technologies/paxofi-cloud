<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Spaceship;

use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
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

/**
 * Spaceship renewal, from its OpenAPI document (THREAT-MODEL-PROVISIONING.md
 * §4.22, PV-179 to PV-186; PV-T101 to PV-T103; R-38). Replies follow the
 * document's schemas and examples.
 */
final class SpaceshipRenewalTest extends TestCase
{
    private const string API_KEY = 'ssk0a1b2c3d4e5f60718293a4b5c6d7e8'; // gitleaks:allow (fake test key)
    private const string API_SECRET = 'sss9f8e7d6c5b4a39281706f5e4d3c2b1'; // gitleaks:allow (fake test secret)
    private const string INFO = '/domains/example.com';
    private const string RENEW = '/domains/example.com/renew';
    /** Our recorded expiry is 30 Apr 2027; Spaceship's is a few hours later (R-34). */
    private const string HELD = '2027-04-30T11:31:13.000Z';
    private const string RENEWED = '2028-04-30T11:31:13.000Z';

    private FakeProviderTransport $transport;
    private StaticCredentialSource $credentials;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
        $this->credentials = new StaticCredentialSource(['spaceship-production' => json_encode(['api_key' => self::API_KEY, 'api_secret' => self::API_SECRET], JSON_THROW_ON_ERROR)]);
    }

    private function registrar(bool $writes = true): SpaceshipRegistrar
    {
        $guard = new RegistrarWriteGuard($writes, new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-14T09:00:00Z')), new RecordingLogger()));

        return new SpaceshipRegistrar(new SpaceshipClient($this->transport, $this->credentials, 'spaceship-production', $guard));
    }

    private static function request(): RenewalRequest
    {
        return new RenewalRequest('example.com', 1, new \DateTimeImmutable('2027-04-30T00:00:00Z'));
    }

    /** @return array<string, mixed> the document's required fields */
    private static function info(string $name = 'example.com', string $status = 'registered', mixed $expiry = self::HELD): array
    {
        return [
            'name' => $name, 'unicodeName' => $name, 'isPremium' => false, 'autoRenew' => false,
            'registrationDate' => '2026-04-30T11:31:13.000Z', 'expirationDate' => $expiry, 'lifecycleStatus' => $status,
            'verificationStatus' => 'success', 'eppStatuses' => ['clientTransferProhibited'], 'suspensions' => [],
            'privacyProtection' => ['contactForm' => true, 'level' => 'high'],
            'nameservers' => ['provider' => 'basic', 'hosts' => ['ns1.example.net', 'ns2.example.net']],
            'contacts' => ['registrant' => '1ZdMXpapqp9sle5dl8BlppTJXAzf5', 'admin' => '1ZdMXpapqp9sle5dl8BlppTJXAzf5', 'tech' => '1ZdMXpapqp9sle5dl8BlppTJXAzf5', 'billing' => '1ZdMXpapqp9sle5dl8BlppTJXAzf5'],
        ];
    }

    /** @param array{string, ?string, bool} $expected */
    private static function assertOutcome(array $expected, JobOutcome $outcome, string $message = ''): void
    {
        self::assertSame($expected, [$outcome->result, $outcome->code, $outcome->uncertain], $message);
    }

    public function testARenewalReadsTheDomainThenSendsSpaceshipsOwnExpiryAndWaitsForConfirm(): void
    {
        $this->transport
            ->expect('GET', self::INFO, 200, self::info())
            ->expectRaw('POST', self::RENEW, 202, '', ['spaceship-async-operationid' => 'abc123xyz']);

        $outcome = $this->registrar()->renew(self::request());

        self::assertOutcome([JobOutcome::RETRY, 'renewal_processing', true], $outcome, 'PV-183: accepted is not finished; only confirm decides');
        self::assertSame(['GET ' . self::INFO, 'POST ' . self::RENEW], $this->transport->calls());
        self::assertSame(['years' => 1, 'currentExpirationDate' => self::HELD], $this->transport->sent[1]['request']->json, 'PV-181, PV-186: the name in the path, the years and Spaceship\'s own expiry, nothing else');
        self::assertSame(self::API_SECRET, $this->transport->sent[1]['secret']);
        $this->transport->assertScriptConsumed();
    }

    public function testADomainInFirstGraceIsStillRenewed(): void
    {
        $this->transport
            ->expect('GET', self::INFO, 200, self::info(status: 'grace1'))
            ->expectRaw('POST', self::RENEW, 202, '');

        self::assertOutcome([JobOutcome::RETRY, 'renewal_processing', true], $this->registrar()->renew(self::request()), 'PV-180');
    }

    /** @return iterable<string, array{string}> */
    public static function notRenewable(): iterable
    {
        yield 'late grace' => ['grace2'];
        yield 'redemption' => ['redemption'];
        yield 'still creating' => ['creating'];
        yield 'unknown' => ['deleted'];
    }

    #[DataProvider('notRenewable')]
    public function testOtherStatusesAreRefundedBeforeAnyWrite(string $status): void
    {
        $this->transport->expect('GET', self::INFO, 200, self::info(status: $status));

        self::assertOutcome([JobOutcome::FAILED, 'registrar_refused', false], $this->registrar()->renew(self::request()), 'PV-180, PV-T103');
        self::assertSame(['GET ' . self::INFO], $this->transport->calls(), 'no renew call');
    }

    public function testADomainAlreadyRenewedElsewhereStopsForStaffWithoutSending(): void
    {
        $this->transport->expect('GET', self::INFO, 200, self::info(expiry: self::RENEWED));

        self::assertOutcome([JobOutcome::NEEDS_STAFF, 'renewed_elsewhere', false], $this->registrar()->renew(self::request()), 'PV-180, PV-T102');
        self::assertSame(['GET ' . self::INFO], $this->transport->calls());
    }

    /** @return iterable<string, array{int, array{string, string, bool}}> */
    public static function readFailures(): iterable
    {
        yield 'not in our account' => [404, [JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar', false]];
        yield 'unauthorised' => [401, [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'scope missing' => [403, [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'redirect' => [302, [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'rate limited' => [429, [JobOutcome::RETRY, 'rate_limited', false]];
        yield 'server error' => [500, [JobOutcome::RETRY, 'registrar_error', false]];
        yield 'invalid' => [422, [JobOutcome::RETRY, 'registrar_error', false]];
    }

    /** @param array{string, string, bool} $expected */
    #[DataProvider('readFailures')]
    public function testAFailedReadIsNeverUncertainAndSendsNoRenewal(int $status, array $expected): void
    {
        $this->transport->expect('GET', self::INFO, $status, ['detail' => 'text we never keep']);

        self::assertOutcome($expected, $this->registrar()->renew(self::request()), 'PV-180: a read buys nothing');
        self::assertSame(['GET ' . self::INFO], $this->transport->calls());
    }

    /** @return iterable<string, array{array<string, mixed>|null}> */
    public static function unusableInfo(): iterable
    {
        yield 'another domain' => [self::info(name: 'other.com')];
        yield 'no expiry' => [self::info(expiry: null)];
        yield 'expiry without offset' => [self::info(expiry: '2027-04-30T11:31:13')];
        yield 'expiry as a number' => [self::info(expiry: 1830252673000)];
        yield 'not json' => [null];
    }

    /** @param array<string, mixed>|null $body */
    #[DataProvider('unusableInfo')]
    public function testAnUnusableReadSendsNoRenewal(?array $body): void
    {
        if ($body === null) {
            $this->transport->expectRaw('GET', self::INFO, 200, '<html>not json</html>');
        } else {
            $this->transport->expect('GET', self::INFO, 200, $body);
        }

        self::assertOutcome([JobOutcome::RETRY, 'registrar_error', false], $this->registrar()->renew(self::request()), 'PV-180, PV-182');
        self::assertSame(['GET ' . self::INFO], $this->transport->calls());
    }

    public function testAReadThatCannotReachSpaceshipIsACertainRetry(): void
    {
        $this->transport->expectFailure('GET', self::INFO);

        self::assertOutcome([JobOutcome::RETRY, 'transport', false], $this->registrar()->renew(self::request()));
    }

    /** @return iterable<string, array{int, array{string, string, bool}}> */
    public static function renewReplies(): iterable
    {
        yield 'other success' => [200, [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'bad request' => [400, [JobOutcome::FAILED, 'registrar_refused', false]];
        yield 'unprocessable' => [422, [JobOutcome::FAILED, 'registrar_refused', false]];
        yield 'not ours' => [404, [JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar', false]];
        yield 'unauthorised' => [401, [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'billing scope missing' => [403, [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'redirect' => [301, [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'rate limited' => [429, [JobOutcome::RETRY, 'rate_limited', false]];
        yield 'server error' => [500, [JobOutcome::RETRY, 'registrar_error', true]];
        yield 'gateway' => [502, [JobOutcome::RETRY, 'registrar_error', true]];
        yield 'conflict' => [409, [JobOutcome::RETRY, 'registrar_error', true]];
    }

    /** @param array{string, string, bool} $expected */
    #[DataProvider('renewReplies')]
    public function testRenewRepliesAreClassifiedAndOnlyRefusalsRefund(int $status, array $expected): void
    {
        $this->transport
            ->expect('GET', self::INFO, 200, self::info())
            ->expect('POST', self::RENEW, $status, ['detail' => 'Error text we never keep'], null, ['spaceship-error-code' => 'business.something']);

        $outcome = $this->registrar()->renew(self::request());

        self::assertOutcome($expected, $outcome, 'PV-183, PV-T101');
        self::assertStringNotContainsString('never keep', (string) $outcome->code);
    }

    public function testARenewThatMayHaveReachedSpaceshipIsUncertain(): void
    {
        $this->transport
            ->expect('GET', self::INFO, 200, self::info())
            ->expectFailure('POST', self::RENEW);

        self::assertOutcome([JobOutcome::RETRY, 'transport', true], $this->registrar()->renew(self::request()), 'PV-183, PV-T101');
    }

    public function testWithWritesOffTheRenewIsNeverSent(): void
    {
        $this->transport->expect('GET', self::INFO, 200, self::info());

        self::assertOutcome([JobOutcome::NEEDS_STAFF, 'writes_disabled', false], $this->registrar(writes: false)->renew(self::request()), 'PV-179, DR-4');
        self::assertSame(['GET ' . self::INFO], $this->transport->calls());
    }

    public function testAMissingCredentialStopsForStaff(): void
    {
        $this->credentials = new StaticCredentialSource([]);

        self::assertOutcome([JobOutcome::NEEDS_STAFF, 'credential_missing', false], $this->registrar()->renew(self::request()));
        self::assertOutcome([JobOutcome::NEEDS_STAFF, 'credential_missing', false], $this->registrar()->confirm(self::request()));
        self::assertSame([], $this->transport->calls());
    }

    public function testConfirmSucceedsOnlyOnOurDomainWithTheRenewedExpiry(): void
    {
        $this->transport->expect('GET', self::INFO, 200, self::info(expiry: self::RENEWED));

        self::assertOutcome([JobOutcome::SUCCEEDED, null, false], $this->registrar()->confirm(self::request()), 'PV-184');
        self::assertSame(['GET ' . self::INFO], $this->transport->calls(), 'confirm never renews');
    }

    /** @return iterable<string, array{int, array<string, mixed>|null, array{string, string, bool}}> */
    public static function confirmReplies(): iterable
    {
        yield 'not renewed yet' => [200, self::info(), [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'another domain' => [200, self::info(name: 'other.com', expiry: self::RENEWED), [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'no date' => [200, self::info(expiry: '30/04/2028'), [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'not json' => [200, null, [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'server error' => [500, ['detail' => 'x'], [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'not ours' => [404, ['detail' => 'x'], [JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar', false]];
        yield 'unauthorised' => [403, ['detail' => 'x'], [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'rate limited' => [429, ['detail' => 'x'], [JobOutcome::RETRY, 'rate_limited', false]];
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array{string, string, bool} $expected
     */
    #[DataProvider('confirmReplies')]
    public function testConfirmRepliesAreClassified(int $status, ?array $body, array $expected): void
    {
        if ($body === null) {
            $this->transport->expectRaw('GET', self::INFO, $status, '{"name":');
        } else {
            $this->transport->expect('GET', self::INFO, $status, $body);
        }

        self::assertOutcome($expected, $this->registrar()->confirm(self::request()), 'PV-184');
        self::assertSame(['GET ' . self::INFO], $this->transport->calls());
    }

    public function testConfirmThatCannotReachSpaceshipStaysUncertain(): void
    {
        $this->transport->expectFailure('GET', self::INFO);

        self::assertOutcome([JobOutcome::RETRY, 'renewal_unconfirmed', true], $this->registrar()->confirm(self::request()));
    }

    /** @return iterable<string, array{mixed, ?string}> */
    public static function dates(): iterable
    {
        yield 'document example' => ['2100-01-01T00:00:00.000Z', '2100-01-01T00:00:00+00:00'];
        yield 'no fraction' => ['2027-04-30T11:31:13Z', '2027-04-30T11:31:13+00:00'];
        yield 'six digits' => ['2027-04-30T11:31:13.123456Z', '2027-04-30T11:31:13+00:00'];
        yield 'offset' => ['2027-04-30T11:31:13+03:00', '2027-04-30T08:31:13+00:00'];
        yield 'negative offset' => ['2027-04-30T23:00:00-05:00', '2027-05-01T04:00:00+00:00'];
        yield 'no offset' => ['2027-04-30T11:31:13.000', null];
        yield 'date only' => ['2027-04-30', null];
        yield 'too long' => ['2027-04-30T11:31:13.1234567+03:00', null];
        yield 'not a day' => ['2027-02-30T00:00:00Z', null];
        yield 'not an hour' => ['2027-04-30T24:00:00Z', null];
        yield 'not a minute' => ['2027-04-30T11:60:00Z', null];
        yield 'offset too large' => ['2027-04-30T11:31:13+15:00', null];
        yield 'trailing newline' => ["2027-04-30T11:31:13Z\n", null];
        yield 'space' => ['2027-04-30 11:31:13Z', null];
        yield 'number' => [1830252673000, null];
        yield 'null' => [null, null];
    }

    #[DataProvider('dates')]
    public function testExpirationDatesAreReadStrictly(mixed $value, ?string $utc): void
    {
        $date = SpaceshipRegistrar::expirationDate($value);

        self::assertSame($utc, $date?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM), 'PV-182');
    }

    public function testTheDailyReadKeepsTheExpiryAndSaysWhenTheDomainIsNotOurs(): void
    {
        // PV-302: the same read and checks as confirm.
        $domain = self::request()->domain;
        $this->transport->expect('GET', self::INFO, 200, self::info(expiry: self::RENEWED));
        self::assertSame('found', $this->registrar()->readDomain($domain, self::request()->expiresBefore)->outcome);
        $this->transport->expect('GET', self::INFO, 404, ['detail' => 'x']);
        self::assertSame(['not_at_registrar', null, null], self::shown($this->registrar()->readDomain($domain, self::request()->expiresBefore)));
        $this->transport->expect('GET', self::INFO, 200, self::info(name: 'other.com', expiry: self::RENEWED));
        self::assertSame(['unknown', null, 'registrar_error'], self::shown($this->registrar()->readDomain($domain, self::request()->expiresBefore)));
        $this->transport->expect('GET', self::INFO, 403, ['detail' => 'x']);
        self::assertSame(['unknown', null, 'registrar_unauthorised'], self::shown($this->registrar()->readDomain($domain, self::request()->expiresBefore)));
    }

    /** @return array{string, ?string, ?string} */
    private static function shown(DomainReading $r): array
    {
        return [$r->outcome, $r->expiry?->format('Y-m-d'), $r->code];
    }
}
