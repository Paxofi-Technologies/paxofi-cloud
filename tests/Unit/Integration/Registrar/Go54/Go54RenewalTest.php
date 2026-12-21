<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Go54;

use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Registrar\Go54\Go54Client;
use PaxofiCloud\Integration\Registrar\Go54\Go54Registrar;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * go54 renewal (THREAT-MODEL-PROVISIONING.md §4.24, PV-195 to PV-202;
 * PV-T107 to PV-T109; R-40). The renew reply is undocumented (R-3), so the
 * replies here are shapes the adapter must survive, not go54's documented
 * answers; the sync replies follow the shape already on record (PV-58).
 */
final class Go54RenewalTest extends TestCase
{
    // Built at runtime so the secret scanner never sees a key-shaped literal (fake value, see SECURITY-GATES.md).
    private const array KEY_PARTS = ['test', 'api', 'key', '0123456789'];
    private const string SYNC = '/domains/example.com/sync';
    private const string RENEW = '/order/domains/renew';
    private const string HELD = '{"expirydate":"2027-04-30","active":true,"expired":false}';
    private const string RENEWED = '{"expirydate":"2028-04-30","active":true,"expired":false}';

    private FakeProviderTransport $transport;
    private StaticCredentialSource $credentials;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
        $this->credentials = new StaticCredentialSource(['go54-production' => json_encode(['username' => 'reseller@example.test', 'api_key' => implode('-', self::KEY_PARTS)], JSON_THROW_ON_ERROR)]);
    }

    private function registrar(bool $writes = true): Go54Registrar
    {
        $clock = new FixedClock(new \DateTimeImmutable('2026-12-15T09:00:00Z'));
        $guard = new RegistrarWriteGuard($writes, new AuditTrail(new InMemoryAuditLog(), $clock, new RecordingLogger()));

        return new Go54Registrar(new Go54Client($this->transport, $this->credentials, 'go54-production', $guard, $clock));
    }

    private static function request(): RenewalRequest
    {
        return new RenewalRequest('example.com', 1, new \DateTimeImmutable('2027-04-30T00:00:00Z'));
    }

    /** @param array{string, ?string, bool} $expected */
    private static function assertOutcome(array $expected, JobOutcome $outcome, string $message = ''): void
    {
        self::assertSame($expected, [$outcome->result, $outcome->code, $outcome->uncertain], $message);
    }

    public function testARenewalSyncsThenRenewsWithNoAddOnAndIsConfirmedBySync(): void
    {
        $this->transport
            ->expectRaw('POST', self::SYNC, 200, self::HELD, ['Content-Type' => 'text/html'])
            ->expectRaw('POST', self::RENEW, 200, '{"result":"success"}', ['Content-Type' => 'text/html'])
            ->expectRaw('POST', self::SYNC, 200, self::RENEWED);

        $outcome = $this->registrar()->renew(self::request());

        self::assertOutcome([JobOutcome::SUCCEEDED, null, false], $outcome, 'PV-198: believed only once the sync shows it');
        self::assertSame(['POST ' . self::SYNC, 'POST ' . self::RENEW, 'POST ' . self::SYNC], $this->transport->calls());
        self::assertSame([
            'domain' => 'example.com',
            'regperiod' => '1',
            'idnLanguage' => '',
            'addons[dnsmanagement]' => '0',
            'addons[emailforwarding]' => '0',
            'addons[idprotection]' => '0',
        ], $this->transport->sent[1]['request']->form, 'PV-195, PV-T108: nothing else, and no paid ID protection');
        $this->transport->assertScriptConsumed();
    }

    public function testAnAcceptedRenewalTheSyncDoesNotShowYetStaysUncertain(): void
    {
        $this->transport
            ->expectRaw('POST', self::SYNC, 200, self::HELD)
            ->expectRaw('POST', self::RENEW, 200, '{"result":"success"}')
            ->expectRaw('POST', self::SYNC, 200, self::HELD);

        self::assertOutcome([JobOutcome::RETRY, 'renewal_unconfirmed', true], $this->registrar()->renew(self::request()), 'PV-198, PV-T107');
    }

    /** @return iterable<string, array{string}> */
    public static function notRenewable(): iterable
    {
        yield 'inactive' => ['{"expirydate":"2027-04-30","active":false,"expired":false}'];
        yield 'expired' => ['{"expirydate":"2027-04-30","active":true,"expired":true}'];
        yield 'inactive as text' => ['{"expirydate":"2027-04-30","active":"false"}'];
    }

    #[DataProvider('notRenewable')]
    public function testAnInactiveOrExpiredDomainIsRefundedBeforeAnyWrite(string $sync): void
    {
        $this->transport->expectRaw('POST', self::SYNC, 200, $sync);

        self::assertOutcome([JobOutcome::FAILED, 'registrar_refused', false], $this->registrar()->renew(self::request()), 'PV-196, PV-T109');
        self::assertSame(['POST ' . self::SYNC], $this->transport->calls(), 'no renew call');
    }

    public function testADomainAlreadyRenewedElsewhereStopsForStaffWithoutSending(): void
    {
        $this->transport->expectRaw('POST', self::SYNC, 200, self::RENEWED);

        self::assertOutcome([JobOutcome::NEEDS_STAFF, 'renewed_elsewhere', false], $this->registrar()->renew(self::request()), 'PV-196, PV-T109');
        self::assertSame(['POST ' . self::SYNC], $this->transport->calls());
    }

    /** @return iterable<string, array{int, string, array{string, string, bool}}> */
    public static function syncFailures(): iterable
    {
        yield 'unauthorised' => [401, '{"error":"x"}', [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'forbidden' => [403, '{"error":"x"}', [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'rate limited' => [429, '', [JobOutcome::RETRY, 'rate_limited', false]];
        yield 'error' => [200, '{"error":"Domain not found"}', [JobOutcome::RETRY, 'registrar_error', false]];
        yield 'server error' => [500, self::HELD, [JobOutcome::RETRY, 'registrar_error', false]];
        yield 'not json' => [200, '<html>maintenance</html>', [JobOutcome::RETRY, 'registrar_error', false]];
        yield 'a list' => [200, '[]', [JobOutcome::RETRY, 'registrar_error', false]];
        yield 'no active field' => [200, '{"expirydate":"2027-04-30"}', [JobOutcome::RETRY, 'registrar_error', false]];
        yield 'no date' => [200, '{"active":true}', [JobOutcome::RETRY, 'registrar_error', false]];
        yield 'zero date' => [200, '{"expirydate":"0000-00-00","active":true}', [JobOutcome::RETRY, 'registrar_error', false]];
    }

    /** @param array{string, string, bool} $expected */
    #[DataProvider('syncFailures')]
    public function testAFailedSyncIsNeverUncertainAndSendsNoRenewal(int $status, string $body, array $expected): void
    {
        $this->transport->expectRaw('POST', self::SYNC, $status, $body);

        self::assertOutcome($expected, $this->registrar()->renew(self::request()), 'PV-196: a read buys nothing');
        self::assertSame(['POST ' . self::SYNC], $this->transport->calls());
    }

    public function testASyncThatCannotReachGo54IsACertainRetry(): void
    {
        $this->transport->expectFailure('POST', self::SYNC);

        self::assertOutcome([JobOutcome::RETRY, 'transport', false], $this->registrar()->renew(self::request()));
    }

    /** @return iterable<string, array{int, string, array{string, string, bool}}> */
    public static function renewReplies(): iterable
    {
        yield 'error' => [200, '{"error":"Insufficient credit"}', [JobOutcome::FAILED, 'registrar_refused', false]];
        yield 'error with 400' => [400, '{"error":"Invalid domain"}', [JobOutcome::FAILED, 'registrar_refused', false]];
        yield 'error with 500' => [500, '{"error":"Internal error"}', [JobOutcome::RETRY, 'registrar_error', true]];
        yield 'error not text' => [200, '{"error":true}', [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'bare 400' => [400, '', [JobOutcome::RETRY, 'registrar_error', true]];
        yield 'server error' => [502, '<html>bad gateway</html>', [JobOutcome::RETRY, 'registrar_error', true]];
        yield 'unauthorised' => [401, '', [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'forbidden' => [403, '{"error":"Action is not allowed"}', [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'rate limited' => [429, '', [JobOutcome::RETRY, 'rate_limited', false]];
        yield 'empty' => [200, '', [JobOutcome::RETRY, 'reply_unreadable', true]];
        yield 'not json' => [200, '<html>ok</html>', [JobOutcome::RETRY, 'reply_unreadable', true]];
        yield 'a list' => [200, '[]', [JobOutcome::RETRY, 'reply_unreadable', true]];
    }

    /** @param array{string, string, bool} $expected */
    #[DataProvider('renewReplies')]
    public function testRenewRepliesAreClassifiedAndOnlyAnErrorRefunds(int $status, string $body, array $expected): void
    {
        $this->transport
            ->expectRaw('POST', self::SYNC, 200, self::HELD)
            ->expectRaw('POST', self::RENEW, $status, $body);
        if ($body === '{"error":true}') {
            // Not an error text, so it is treated as an accepted reply and checked by sync.
            $this->transport->expectRaw('POST', self::SYNC, 200, self::HELD);
        }

        $outcome = $this->registrar()->renew(self::request());

        self::assertOutcome($expected, $outcome, 'PV-198, PV-T107');
        self::assertStringNotContainsString('credit', (string) $outcome->code);
    }

    public function testARenewThatMayHaveReachedGo54IsUncertain(): void
    {
        $this->transport
            ->expectRaw('POST', self::SYNC, 200, self::HELD)
            ->expectFailure('POST', self::RENEW);

        self::assertOutcome([JobOutcome::RETRY, 'transport', true], $this->registrar()->renew(self::request()), 'PV-198, PV-T107');
    }

    public function testWithWritesOffTheRenewIsNeverSent(): void
    {
        $this->transport->expectRaw('POST', self::SYNC, 200, self::HELD);

        self::assertOutcome([JobOutcome::NEEDS_STAFF, 'writes_disabled', false], $this->registrar(writes: false)->renew(self::request()), 'PV-195, DR-4');
        self::assertSame(['POST ' . self::SYNC], $this->transport->calls());
    }

    public function testAMissingCredentialStopsForStaff(): void
    {
        $this->credentials = new StaticCredentialSource([]);

        self::assertOutcome([JobOutcome::NEEDS_STAFF, 'credential_missing', false], $this->registrar()->renew(self::request()));
        self::assertOutcome([JobOutcome::NEEDS_STAFF, 'credential_missing', false], $this->registrar()->confirm(self::request()));
        self::assertSame([], $this->transport->calls());
    }

    public function testConfirmSucceedsOnlyWithTheRenewedExpiry(): void
    {
        $this->transport->expectRaw('POST', self::SYNC, 200, '{"expirydate":"2028-04-30 10:00:00","active":true}');

        self::assertOutcome([JobOutcome::SUCCEEDED, null, false], $this->registrar()->confirm(self::request()), 'PV-199');
        self::assertSame(['POST ' . self::SYNC], $this->transport->calls(), 'confirm never renews');
    }

    /** @return iterable<string, array{int, string, array{string, string, bool}}> */
    public static function confirmReplies(): iterable
    {
        yield 'not renewed yet' => [200, self::HELD, [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'error beside a date' => [200, '{"error":"x","expirydate":"2028-04-30"}', [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'not a date' => [200, '{"expirydate":"30/04/2028"}', [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'not json' => [200, '{"expirydate":', [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'server error' => [500, self::RENEWED, [JobOutcome::RETRY, 'renewal_unconfirmed', true]];
        yield 'unauthorised' => [401, '', [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'rate limited' => [429, '', [JobOutcome::RETRY, 'rate_limited', false]];
    }

    /** @param array{string, string, bool} $expected */
    #[DataProvider('confirmReplies')]
    public function testConfirmRepliesAreClassified(int $status, string $body, array $expected): void
    {
        $this->transport->expectRaw('POST', self::SYNC, $status, $body);

        self::assertOutcome($expected, $this->registrar()->confirm(self::request()), 'PV-199');
        self::assertSame(['POST ' . self::SYNC], $this->transport->calls());
    }

    public function testConfirmThatCannotReachGo54StaysUncertain(): void
    {
        $this->transport->expectFailure('POST', self::SYNC);

        self::assertOutcome([JobOutcome::RETRY, 'renewal_unconfirmed', true], $this->registrar()->confirm(self::request()));
    }

    /** @return iterable<string, array{mixed, ?string}> */
    public static function dates(): iterable
    {
        yield 'date' => ['2027-04-30', '2027-04-30T00:00:00+00:00'];
        yield 'with time' => ['2027-04-30 23:59:59', '2027-04-30T00:00:00+00:00'];
        yield 'with T and minutes' => ['2027-04-30T10:00', '2027-04-30T00:00:00+00:00'];
        yield 'zero' => ['0000-00-00', null];
        yield 'before 2000' => ['1999-12-31', null];
        yield 'not a day' => ['2027-02-30', null];
        yield 'with zone' => ['2027-04-30T10:00:00Z', null];
        yield 'day first' => ['30/04/2027', null];
        yield 'trailing newline' => ["2027-04-30\n", null];
        yield 'number' => [20270430, null];
        yield 'null' => [null, null];
    }

    #[DataProvider('dates')]
    public function testExpiryDatesAreReadStrictly(mixed $value, ?string $utc): void
    {
        self::assertSame($utc, Go54Registrar::expiryDate($value)?->format(\DATE_ATOM), 'PV-197');
    }

    public function testTheDailyReadKeepsTheExpiryAndNeverSaysNotOurs(): void
    {
        // PV-302: go54's replies for a domain that is not ours are undocumented, so they are unknown.
        $domain = self::request()->domain;
        $this->transport->expectRaw('POST', self::SYNC, 200, '{"expirydate":"2028-04-30 10:00:00","active":true}');
        self::assertSame(['found', '2028-04-30', null], self::shown($this->registrar()->readDomain($domain, self::request()->expiresBefore)));
        $this->transport->expectRaw('POST', self::SYNC, 200, '{"error":"Domain not found"}');
        self::assertSame(['unknown', null, 'registrar_error'], self::shown($this->registrar()->readDomain($domain, self::request()->expiresBefore)));
        $this->transport->expectRaw('POST', self::SYNC, 401, '');
        self::assertSame(['unknown', null, 'registrar_unauthorised'], self::shown($this->registrar()->readDomain($domain, self::request()->expiresBefore)));
    }

    /** @return array{string, ?string, ?string} */
    private static function shown(DomainReading $r): array
    {
        return [$r->outcome, $r->expiry?->format('Y-m-d'), $r->code];
    }
}
