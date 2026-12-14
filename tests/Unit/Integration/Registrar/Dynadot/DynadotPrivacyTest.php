<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Dynadot;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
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

/** THREAT-MODEL-PROVISIONING.md §4.16, PV-128 to PV-131; PV-T81, PV-T82. */
final class DynadotPrivacyTest extends TestCase
{
    private const string API_KEY = 'dy0a1b2c3d4e5f60718293a4b5c6d7e8f'; // gitleaks:allow (fake test key)
    private const string API_SECRET = 'dysecret-9f8e7d6c5b4a'; // gitleaks:allow (fake test secret)
    private const string REQUEST_ID = '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b';
    private const string PRIVACY = '/domains/example.com/privacy';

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
            self::fail('a privacy call never waits inside the call');
        }, static fn (): string => self::REQUEST_ID));
    }

    public function testSendsFullOrOffSignedAndSucceedsOnDynadotsOwn200(): void
    {
        $this->transport->expect('PUT', self::PRIVACY, 200, ['code' => 200, 'message' => 'Success']);
        $this->transport->expect('PUT', self::PRIVACY, 200, ['code' => 200, 'message' => 'Success']);

        $private = $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private);
        $public = $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Public);

        self::assertSame(JobOutcome::SUCCEEDED, $private->result);
        self::assertSame(JobOutcome::SUCCEEDED, $public->result);
        // PV-128: `full` and `off` only; `partial` is never sent.
        self::assertSame(['privacy_level' => 'full'], $this->transport->sent[0]['request']->json);
        self::assertSame(['privacy_level' => 'off'], $this->transport->sent[1]['request']->json);

        $sent = $this->transport->sent[0];
        $request = $sent['request'];
        self::assertSame('https://api.dynadot.com/restful/v2', $sent['baseUrl']);
        self::assertSame([self::API_KEY, 'dynadot-production'], [$sent['secret'], $sent['credentialId']]);
        self::assertSame(DynadotSignature::compute(self::API_KEY, self::API_SECRET, '/restful/v2' . self::PRIVACY, self::REQUEST_ID, (string) $request->encodedJson()), $request->headers['X-Signature']);
    }

    /** @return iterable<string, array{int, int, string, string, ?string}> */
    public static function answers(): iterable
    {
        yield 'unauthorised key' => [401, 401, JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', 'The provided API key is invalid'];
        yield 'not allowed full privacy (PV-T82)' => [403, 403, JobOutcome::NEEDS_STAFF, 'privacy_refused', 'The example.com is not allowed to set full privacy.'];
        yield 'not supported' => [400, 400, JobOutcome::NEEDS_STAFF, 'privacy_refused', 'The example.com not support privacy.'];
        yield 'not in the account' => [404, 404, JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar', 'Can not find the example.com in the account.'];
        yield 'try again later' => [409, 409, JobOutcome::RETRY, 'provider_error', 'Could not set example.com to privacy. Try again later.'];
        yield 'rate limited' => [429, 429, JobOutcome::RETRY, 'rate_limited', 'Rate limit exceeded.'];
        yield 'internal error' => [500, 500, JobOutcome::RETRY, 'provider_error', 'Unexpected internal server error'];
        // PV-T81: HTTP 200 with an error code in the body is not a success.
        yield 'error code inside a 200' => [200, 403, JobOutcome::NEEDS_STAFF, 'privacy_refused', 'The example.com is not allowed to change privacy setting.'];
        yield 'error code inside a 200, retried' => [200, 500, JobOutcome::RETRY, 'provider_error', 'Unexpected internal server error'];
    }

    #[DataProvider('answers')]
    public function testDynadotsCodesMapToFixedOutcomes(int $http, int $code, string $result, string $outcomeCode, string $message): void
    {
        $this->transport->expect('PUT', self::PRIVACY, $http, ['code' => $code, 'message' => $message]);

        $outcome = $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private);

        self::assertSame([$result, $outcomeCode], [$outcome->result, $outcome->code]);
        self::assertFalse($outcome->uncertain, 'PV-118: setting a level twice costs nothing, so nothing is uncertain');
    }

    public function testAnUnreadableReplyIsNeverASuccess(): void
    {
        $this->transport->expectRaw('PUT', self::PRIVACY, 200, '<html>maintenance</html>');
        $this->transport->expectRaw('PUT', self::PRIVACY, 200, '');

        foreach ([0, 1] as $_) {
            $outcome = $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private);
            self::assertSame([JobOutcome::RETRY, 'provider_error'], [$outcome->result, $outcome->code], 'PV-131');
        }
    }

    public function testARedirectIsUnauthorised(): void
    {
        $this->transport->expectRaw('PUT', self::PRIVACY, 302, '');

        self::assertSame('registrar_unauthorised', $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private)->code);
    }

    public function testWithWritesOffOrNoKeyNothingIsSent(): void
    {
        $off = $this->registrar(writes: false)->changePrivacy('example.com', WhoisPrivacy::Private);
        self::assertSame([JobOutcome::NEEDS_STAFF, 'writes_disabled'], [$off->result, $off->code], 'PV-128: the write guard is asked first');

        $this->credentials = new StaticCredentialSource([]);
        self::assertSame('credential_missing', $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private)->code);
        self::assertSame([], $this->transport->sent);
    }
}
