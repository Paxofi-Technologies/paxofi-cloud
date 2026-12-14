<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Privacy;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Integration\Registrar\Privacy\PrivacyReply;
use PaxofiCloud\Integration\Registrar\Simulated\SimulatedRegistrar;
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
 * Privacy calls at Spaceship and the staging simulator, and the fixed
 * classification of replies (THREAT-MODEL-PROVISIONING.md PV-119, PV-120,
 * PV-126; PV-T74, PV-T80).
 */
final class DomainPrivacyChangerTest extends TestCase
{
    private const string PATH = '/domains/example.com/privacy/preference';

    private FakeProviderTransport $transport;
    private StaticCredentialSource $credentials;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
        $this->credentials = new StaticCredentialSource(['spaceship-production' => '{"api_key":"abcdefgh12","api_secret":"secret-1234"}']);
    }

    private function spaceship(bool $writes = true): SpaceshipRegistrar
    {
        $guard = new RegistrarWriteGuard($writes, new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-14T09:00:00Z')), new RecordingLogger()));

        return new SpaceshipRegistrar(new SpaceshipClient($this->transport, $this->credentials, 'spaceship-production', $guard));
    }

    public function testSpaceshipIsAskedForHighPrivacyOrPublicWithItsConfirmationFlag(): void
    {
        $this->transport->expectRaw('PUT', self::PATH, 204, '')->expectRaw('PUT', self::PATH, 204, '');

        self::assertSame(JobOutcome::SUCCEEDED, $this->spaceship()->changePrivacy('example.com', WhoisPrivacy::Private)->result);
        self::assertSame(JobOutcome::SUCCEEDED, $this->spaceship()->changePrivacy('example.com', WhoisPrivacy::Public)->result);

        self::assertSame(['privacyLevel' => 'high', 'userConsent' => true], $this->transport->sent[0]['request']->json);
        self::assertSame(['privacyLevel' => 'public', 'userConsent' => true], $this->transport->sent[1]['request']->json);
        $this->transport->assertScriptConsumed();
    }

    public function testWithWritesOffNothingIsSentAndStaffAreAsked(): void
    {
        $outcome = $this->spaceship(writes: false)->changePrivacy('example.com', WhoisPrivacy::Private);

        self::assertSame([JobOutcome::NEEDS_STAFF, 'writes_disabled'], [$outcome->result, $outcome->code]);
        self::assertSame([], $this->transport->sent);
        self::assertSame(0, $this->credentials->loads);
    }

    public function testAMissingCredentialAndATransportFailure(): void
    {
        $this->credentials = new StaticCredentialSource([]);
        $outcome = $this->spaceship()->changePrivacy('example.com', WhoisPrivacy::Private);
        self::assertSame([JobOutcome::NEEDS_STAFF, 'credential_missing'], [$outcome->result, $outcome->code]);

        $this->credentials = new StaticCredentialSource(['spaceship-production' => '{"api_key":"abcdefgh12","api_secret":"secret-1234"}']);
        $this->transport->expectFailure('PUT', self::PATH);
        $outcome = $this->spaceship()->changePrivacy('example.com', WhoisPrivacy::Private);
        self::assertSame([JobOutcome::RETRY, 'transport', false], [$outcome->result, $outcome->code, $outcome->uncertain]);
    }

    /** @return array<int|string, array{int, string, ?string}> */
    public static function replies(): array
    {
        return [
            '204' => [204, JobOutcome::SUCCEEDED, null],
            '200' => [200, JobOutcome::SUCCEEDED, null],
            '401' => [401, JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'],
            '403 (scope missing, PV-121)' => [403, JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'],
            '400' => [400, JobOutcome::NEEDS_STAFF, 'privacy_refused'],
            '422' => [422, JobOutcome::NEEDS_STAFF, 'privacy_refused'],
            '404' => [404, JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar'],
            '429' => [429, JobOutcome::RETRY, 'rate_limited'],
            '500' => [500, JobOutcome::RETRY, 'provider_error'],
            '503' => [503, JobOutcome::RETRY, 'provider_error'],
        ];
    }

    #[DataProvider('replies')]
    public function testEveryReplyHasAFixedOutcomeAndNoProviderText(int $status, string $result, ?string $code): void
    {
        $this->transport->expect('PUT', self::PATH, $status, ['title' => 'Contact jane@example.com about +234 801', 'detail' => 'balance too low']);
        $outcome = $this->spaceship()->changePrivacy('example.com', WhoisPrivacy::Private);

        self::assertSame([$result, $code], [$outcome->result, $outcome->code]);
        self::assertFalse($outcome->uncertain, 'setting a level twice is harmless, so nothing is uncertain');
        self::assertNull($outcome->providerRef);
        self::assertEquals($outcome, PrivacyReply::ofStatus($status));
    }

    public function testTheSimulatorChangesOnlyItsOwnDomainsAndCanRefuse(): void
    {
        $simulator = new SimulatedRegistrar('spaceship', 'staging');

        self::assertTrue($simulator->simulated());
        self::assertSame(JobOutcome::SUCCEEDED, $simulator->changePrivacy('example.com', WhoisPrivacy::Public)->result);
        $refused = $simulator->changePrivacy(SimulatedRegistrar::PRIVACY_REFUSED . 'x.com', WhoisPrivacy::Private);
        self::assertSame([JobOutcome::NEEDS_STAFF, 'privacy_refused'], [$refused->result, $refused->code]);
        self::assertFalse($this->spaceship()->simulated());
    }
}
