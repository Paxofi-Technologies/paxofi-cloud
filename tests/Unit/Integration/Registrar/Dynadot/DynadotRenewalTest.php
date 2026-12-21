<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Dynadot;

use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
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

/**
 * Dynadot renewal, from its RESTful v2 documentation (THREAT-MODEL-PROVISIONING.md
 * §4.23, PV-187 to PV-194; PV-T104 to PV-T106; R-39). Replies follow the
 * documented shapes: a numeric `code`, and dates in Unix milliseconds.
 */
final class DynadotRenewalTest extends TestCase
{
    private const string API_KEY = 'dy0a1b2c3d4e5f60718293a4b5c6d7e8f'; // gitleaks:allow (fake test key)
    private const string API_SECRET = 'dysecret-9f8e7d6c5b4a'; // gitleaks:allow (fake test secret)
    private const string REQUEST_ID = '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b';
    private const string INFO = '/domains/example.com';
    private const string RENEW = '/domains/example.com/renew';
    /** Our recorded expiry is 30 Apr 2027; Dynadot's is a few hours later: 2027-04-30T11:31:13Z. */
    private const int HELD = 1_809_084_673_000;
    /** 2028-04-30T11:31:13Z */
    private const int RENEWED = 1_840_707_073_000;

    private FakeProviderTransport $transport;
    private StaticCredentialSource $credentials;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
        $this->credentials = new StaticCredentialSource(['dynadot-production' => json_encode(['api_key' => self::API_KEY, 'api_secret' => self::API_SECRET], JSON_THROW_ON_ERROR)]);
    }

    private function registrar(bool $writes = true): DynadotRegistrar
    {
        $guard = new RegistrarWriteGuard($writes, new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-14T09:00:00Z')), new RecordingLogger()));

        return new DynadotRegistrar(new DynadotClient($this->transport, $this->credentials, 'dynadot-production', DynadotEnvironment::Live, $guard, static function (int $ms): void {
            self::fail('a renewal call never waits inside the call');
        }, static fn (): string => self::REQUEST_ID));
    }

    private static function request(): RenewalRequest
    {
        return new RenewalRequest('example.com', 1, new \DateTimeImmutable('2027-04-30T00:00:00Z'));
    }

    /** @return array<string, mixed> */
    private static function info(string $name = 'example.com', string $status = 'active', mixed $expiry = self::HELD): array
    {
        return ['code' => 200, 'message' => 'Success', 'data' => ['domain_info' => [
            'domain_name' => $name, 'expiration_date' => $expiry, 'registration_date' => 1_777_548_673_000,
            'status' => $status, 'privacy' => 'full', 'is_for_sale' => false, 'renew_option' => 'do not renew',
            'disabled' => 'no', 'hold' => 'no', 'locked' => 'yes',
        ]]];
    }

    /** @return array<string, mixed> */
    private static function renewed(mixed $expiry = self::RENEWED): array
    {
        return ['code' => 200, 'message' => 'Success', 'data' => ['domain_name' => 'example.com', 'expiration_date' => $expiry]];
    }

    /** @param array{string, ?string, bool} $expected */
    private static function assertOutcome(array $expected, JobOutcome $outcome, string $message = ''): void
    {
        self::assertSame($expected, [$outcome->result, $outcome->code, $outcome->uncertain], $message);
    }

    public function testARenewalReadsTheDomainThenSendsDynadotsOwnExpiryYearSigned(): void
    {
        $this->transport
            ->expect('GET', self::INFO, 200, self::info())
            ->expect('POST', self::RENEW, 200, self::renewed());

        $outcome = $this->registrar()->renew(self::request());

        self::assertOutcome([JobOutcome::SUCCEEDED, null, false], $outcome, 'PV-190: a 200 with the renewed expiry');
        self::assertSame(['GET ' . self::INFO, 'POST ' . self::RENEW], $this->transport->calls());
        $sent = $this->transport->sent[1];
        $request = $sent['request'];
        self::assertSame(['duration' => 1, 'year' => 2027, 'currency' => 'usd', 'no_renew_if_late_renew_fee_needed' => true], $request->json, 'PV-187: no coupon, no late fee, the year Dynadot holds');
        self::assertSame([self::API_KEY, 'dynadot-production'], [$sent['secret'], $sent['credentialId']]);
        self::assertSame(DynadotSignature::compute(self::API_KEY, self::API_SECRET, '/restful/v2' . self::RENEW, self::REQUEST_ID, (string) $request->encodedJson()), $request->headers['X-Signature']);
        $this->transport->assertScriptConsumed();
    }

    public function testTheYearIsDynadotsUtcYearEvenOnNewYearsEve(): void
    {
        // 2027-12-31T23:30:00Z; our record says 1 Jan 2028 in a later zone.
        $held = 1_830_295_800_000;
        $this->transport
            ->expect('GET', self::INFO, 200, self::info(expiry: $held))
            ->expect('POST', self::RENEW, 200, self::renewed($held + 31_536_000_000));

        $request = new RenewalRequest('example.com', 1, new \DateTimeImmutable('2028-01-01T00:00:00Z'));

        self::assertOutcome([JobOutcome::SUCCEEDED, null, false], $this->registrar()->renew($request));
        self::assertSame(2027, $this->transport->sent[1]['request']->json['year'] ?? null, 'PV-187, R-39');
    }

    /** @return iterable<string, array{string}> */
    public static function notRenewable(): iterable
    {
        yield 'expired' => ['expired'];
        yield 'grace' => ['deleted grace'];
        yield 'redemption' => ['redemption'];
        yield 'pending' => ['pending'];
        yield 'upper case' => ['ACTIVE'];
    }

    #[DataProvider('notRenewable')]
    public function testOtherStatusesAreRefundedBeforeAnyWrite(string $status): void
    {
        $this->transport->expect('GET', self::INFO, 200, self::info(status: $status));

        self::assertOutcome([JobOutcome::FAILED, 'registrar_refused', false], $this->registrar()->renew(self::request()), 'PV-188, PV-T106');
        self::assertSame(['GET ' . self::INFO], $this->transport->calls(), 'no renew call');
    }

    public function testADomainAlreadyRenewedElsewhereStopsForStaffWithoutSending(): void
    {
        $this->transport->expect('GET', self::INFO, 200, self::info(expiry: self::RENEWED));

        self::assertOutcome([JobOutcome::NEEDS_STAFF, 'renewed_elsewhere', false], $this->registrar()->renew(self::request()), 'PV-188, PV-T105');
        self::assertSame(['GET ' . self::INFO], $this->transport->calls());
    }

    /** @return iterable<string, array{int, array<string, mixed>, array{string, string, bool}}> */
    public static function readFailures(): iterable
    {
        yield 'not in our account' => [404, ['code' => 404, 'message' => 'x'], [JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar', false]];
        yield 'not in our account, inside a 200' => [200, ['code' => 404, 'message' => 'x'], [JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar', false]];
        yield 'unauthorised' => [401, ['code' => 401, 'message' => 'x'], [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'forbidden' => [403, ['code' => 403, 'message' => 'x'], [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'redirect' => [302, ['code' => 200], [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'rate limited' => [429, ['code' => 429, 'message' => 'x'], [JobOutcome::RETRY, 'rate_limited', false]];
        yield 'server error' => [500, ['code' => 500, 'message' => 'x'], [JobOutcome::RETRY, 'registrar_error', false]];
        yield 'server error under a 200 code' => [500, ['code' => 200], [JobOutcome::RETRY, 'registrar_error', false]];
        yield 'offline' => [503, ['code' => 503, 'message' => 'x'], [JobOutcome::RETRY, 'registrar_error', false]];
    }

    /**
     * @param array<string, mixed> $body
     * @param array{string, string, bool} $expected
     */
    #[DataProvider('readFailures')]
    public function testAFailedReadIsNeverUncertainAndSendsNoRenewal(int $status, array $body, array $expected): void
    {
        $this->transport->expect('GET', self::INFO, $status, $body);

        self::assertOutcome($expected, $this->registrar()->renew(self::request()), 'PV-188: a read buys nothing');
        self::assertSame(['GET ' . self::INFO], $this->transport->calls());
    }

    /** @return iterable<string, array{array<string, mixed>|null}> */
    public static function unusableInfo(): iterable
    {
        yield 'another domain' => [self::info(name: 'other.com')];
        yield 'no expiry' => [self::info(expiry: null)];
        yield 'expiry in seconds' => [self::info(expiry: 1_809_084_673)];
        yield 'expiry as text' => [self::info(expiry: '2027-04-30')];
        yield 'expiry as a float' => [self::info(expiry: 1809084673000.5)];
        yield 'no domain_info' => [['code' => 200, 'message' => 'Success', 'data' => []]];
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

        self::assertOutcome([JobOutcome::RETRY, 'registrar_error', false], $this->registrar()->renew(self::request()), 'PV-188, PV-189');
        self::assertSame(['GET ' . self::INFO], $this->transport->calls());
    }

    public function testAReadThatCannotReachDynadotIsACertainRetry(): void
    {
        $this->transport->expectFailure('GET', self::INFO);

        self::assertOutcome([JobOutcome::RETRY, 'transport', false], $this->registrar()->renew(self::request()));
    }

    /** @return iterable<string, array{int, array<string, mixed>|null, array{string, string, bool}}> */
    public static function renewReplies(): iterable
    {
        yield 'success without a date' => [200, ['code' => 200, 'message' => 'Success', 'data' => ['domain_name' => 'example.com']], [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'success with the old date' => [200, self::renewed(self::HELD), [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'success, not json' => [200, null, [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'year mismatch' => [400, ['code' => 400, 'message' => 'Expiration year does not match'], [JobOutcome::FAILED, 'registrar_refused', false]];
        yield 'refusal inside a 200' => [200, ['code' => 400, 'message' => 'Registrant unverified'], [JobOutcome::FAILED, 'registrar_refused', false]];
        yield 'refusal as digits' => [200, ['code' => '400', 'message' => 'x'], [JobOutcome::FAILED, 'registrar_refused', false]];
        yield 'unauthorised' => [401, ['code' => 401, 'message' => 'x'], [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'balance' => [402, ['code' => 402, 'message' => 'Insufficient funds'], [JobOutcome::NEEDS_STAFF, 'registrar_balance_low', false]];
        yield 'balance inside a 200' => [200, ['code' => 402, 'message' => 'x'], [JobOutcome::NEEDS_STAFF, 'registrar_balance_low', false]];
        yield 'cannot renew yet' => [403, ['code' => 403, 'message' => 'This domain cant renew yet'], [JobOutcome::NEEDS_STAFF, 'registrar_refused', false]];
        yield 'not ours' => [404, ['code' => 404, 'message' => 'x'], [JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar', false]];
        yield 'redirect' => [301, ['code' => 200], [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'rate limited' => [429, ['code' => 429, 'message' => 'x'], [JobOutcome::RETRY, 'rate_limited', false]];
        yield 'order exists already' => [409, ['code' => 409, 'message' => 'Order exists already'], [JobOutcome::RETRY, 'registrar_error', true]];
        yield 'late fee' => [409, ['code' => 409, 'message' => 'late renew fee'], [JobOutcome::RETRY, 'registrar_error', true]];
        yield 'price failure' => [500, ['code' => 500, 'message' => 'Failed get price'], [JobOutcome::RETRY, 'registrar_error', true]];
        yield 'registry offline' => [503, ['code' => 503, 'message' => 'x'], [JobOutcome::RETRY, 'registrar_error', true]];
        yield 'odd code' => [200, ['code' => 9999, 'message' => 'x'], [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array{string, string, bool} $expected
     */
    #[DataProvider('renewReplies')]
    public function testRenewRepliesAreClassifiedAndOnlyRefusalsRefund(int $status, ?array $body, array $expected): void
    {
        $this->transport->expect('GET', self::INFO, 200, self::info());
        if ($body === null) {
            $this->transport->expectRaw('POST', self::RENEW, $status, '<html>maintenance</html>');
        } else {
            $this->transport->expect('POST', self::RENEW, $status, $body);
        }

        $outcome = $this->registrar()->renew(self::request());

        self::assertOutcome($expected, $outcome, 'PV-190, PV-T104');
    }

    public function testARenewThatMayHaveReachedDynadotIsUncertain(): void
    {
        $this->transport
            ->expect('GET', self::INFO, 200, self::info())
            ->expectFailure('POST', self::RENEW);

        self::assertOutcome([JobOutcome::RETRY, 'transport', true], $this->registrar()->renew(self::request()), 'PV-190, PV-T104');
    }

    public function testWithWritesOffTheRenewIsNeverSent(): void
    {
        $this->transport->expect('GET', self::INFO, 200, self::info());

        self::assertOutcome([JobOutcome::NEEDS_STAFF, 'writes_disabled', false], $this->registrar(writes: false)->renew(self::request()), 'DR-4');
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

        self::assertOutcome([JobOutcome::SUCCEEDED, null, false], $this->registrar()->confirm(self::request()), 'PV-191');
        self::assertSame(['GET ' . self::INFO], $this->transport->calls(), 'confirm never renews');
    }

    /** @return iterable<string, array{int, array<string, mixed>|null, array{string, string, bool}}> */
    public static function confirmReplies(): iterable
    {
        yield 'not renewed yet' => [200, self::info(), [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'another domain' => [200, self::info(name: 'other.com', expiry: self::RENEWED), [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'no date' => [200, self::info(expiry: '30/04/2028'), [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'not json' => [200, null, [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'server error' => [500, ['code' => 500], [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'not ours' => [404, ['code' => 404], [JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar', false]];
        yield 'unauthorised' => [401, ['code' => 401], [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'rate limited' => [429, ['code' => 429], [JobOutcome::RETRY, 'rate_limited', false]];
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array{string, string, bool} $expected
     */
    #[DataProvider('confirmReplies')]
    public function testConfirmRepliesAreClassified(int $status, ?array $body, array $expected): void
    {
        if ($body === null) {
            $this->transport->expectRaw('GET', self::INFO, $status, '{"code":');
        } else {
            $this->transport->expect('GET', self::INFO, $status, $body);
        }

        self::assertOutcome($expected, $this->registrar()->confirm(self::request()), 'PV-191');
        self::assertSame(['GET ' . self::INFO], $this->transport->calls());
    }

    public function testConfirmThatCannotReachDynadotStaysUncertain(): void
    {
        $this->transport->expectFailure('GET', self::INFO);

        self::assertOutcome([JobOutcome::RETRY, 'renewal_unconfirmed', true], $this->registrar()->confirm(self::request()));
    }

    /** @return iterable<string, array{mixed, ?string}> */
    public static function dates(): iterable
    {
        yield 'integer' => [self::HELD, '2027-04-30T11:31:13+00:00'];
        yield 'digits' => ['1809084673000', '2027-04-30T11:31:13+00:00'];
        yield 'milliseconds dropped' => [1_809_084_673_999, '2027-04-30T11:31:13+00:00'];
        yield 'first instant' => [946_684_800_000, '2000-01-01T00:00:00+00:00'];
        yield 'before 2000' => [946_684_799_999, null];
        yield '2200' => [7_258_118_400_000, null];
        yield 'seconds' => [1_809_084_673, null];
        yield 'negative' => [-1_809_084_673_000, null];
        yield 'leading zero' => ['01809084673000', null];
        yield 'signed digits' => ['+1809084673000', null];
        yield 'trailing newline' => ["1809084673000\n", null];
        yield 'float' => [1809084673000.0, null];
        yield 'iso text' => ['2027-04-30T11:31:13Z', null];
        yield 'boolean' => [true, null];
        yield 'null' => [null, null];
    }

    #[DataProvider('dates')]
    public function testExpirationDatesAreReadStrictly(mixed $value, ?string $utc): void
    {
        $date = DynadotRegistrar::expirationDate($value);

        self::assertSame($utc, $date?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM), 'PV-189');
    }

    public function testTheDailyReadKeepsTheExpiryAndSaysWhenTheDomainIsNotOurs(): void
    {
        // PV-302: the same read and checks as confirm.
        $domain = self::request()->domain;
        $this->transport->expect('GET', self::INFO, 200, self::info(expiry: self::RENEWED));
        self::assertSame('found', $this->registrar()->readDomain($domain, self::request()->expiresBefore)->outcome);
        $this->transport->expect('GET', self::INFO, 404, ['code' => 404]);
        self::assertSame(['not_at_registrar', null, null], self::shown($this->registrar()->readDomain($domain, self::request()->expiresBefore)));
        $this->transport->expect('GET', self::INFO, 429, ['code' => 429]);
        self::assertSame(['unknown', null, 'rate_limited'], self::shown($this->registrar()->readDomain($domain, self::request()->expiresBefore)));
    }

    /** @return array{string, ?string, ?string} */
    private static function shown(DomainReading $r): array
    {
        return [$r->outcome, $r->expiry?->format('Y-m-d'), $r->code];
    }
}
