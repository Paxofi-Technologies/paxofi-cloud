<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Go54;

use PaxofiCloud\Application\Audit\AuditTrail;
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
 * go54 name servers (THREAT-MODEL-PROVISIONING.md §4.26, PV-211, PV-214 to
 * PV-216; PV-T113; R-42). The success reply is undocumented (R-3), so the
 * replies here are shapes the adapter must survive, not go54's answers.
 */
final class Go54NameServerTest extends TestCase
{
    // Built at runtime so the secret scanner never sees a key-shaped literal (fake value, see SECURITY-GATES.md).
    private const array KEY_PARTS = ['test', 'api', 'key', '0123456789'];
    private const string PATH = '/domains/example.com.ng/nameservers';
    private const array HOSTS = ['ns1.host.net', 'ns2.host.net', 'ns3.host.net'];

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

    /** @param array{string, ?string, bool} $expected */
    private static function assertOutcome(array $expected, JobOutcome $outcome, string $message = ''): void
    {
        self::assertSame($expected, [$outcome->result, $outcome->code, $outcome->uncertain], $message);
    }

    private function change(): JobOutcome
    {
        return $this->registrar()->changeNameServers('example.com.ng', self::HOSTS);
    }

    public function testPostsTheDomainAndTheIndexedHostsAndNothingElse(): void
    {
        $this->transport->expectRaw('POST', self::PATH, 200, '{"result":"success"}', ['Content-Type' => 'text/html']);

        self::assertOutcome([JobOutcome::SUCCEEDED, null, false], $this->change());
        self::assertSame(['POST ' . self::PATH], $this->transport->calls());
        // PV-214, PV-T113: the name and the hosts in order; nothing else.
        self::assertSame([
            'domain' => 'example.com.ng',
            'nameservers[0]' => 'ns1.host.net',
            'nameservers[1]' => 'ns2.host.net',
            'nameservers[2]' => 'ns3.host.net',
        ], $this->transport->sent[0]['request']->form);
        $this->transport->assertScriptConsumed();
    }

    /** @return iterable<string, array{int, string, array{string, ?string, bool}}> */
    public static function replies(): iterable
    {
        yield 'empty object' => [200, '{}', [JobOutcome::SUCCEEDED, null, false]];
        yield 'error in a 200' => [200, '{"error":"Invalid nameserver"}', [JobOutcome::FAILED, 'nameservers_refused', false]];
        yield 'non-string error in a 200' => [200, '{"error":true}', [JobOutcome::RETRY, 'provider_error', false]];
        yield 'list in a 200' => [200, '[]', [JobOutcome::RETRY, 'provider_error', false]];
        yield 'not json in a 200' => [200, '<html>ok</html>', [JobOutcome::RETRY, 'provider_error', false]];
        yield 'empty 200' => [200, '', [JobOutcome::RETRY, 'provider_error', false]];
        yield 'bad request' => [400, '{"error":"Nameserver 1 is required"}', [JobOutcome::FAILED, 'nameservers_refused', false]];
        yield 'unauthorised' => [401, '{"error":"x"}', [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'forbidden or wallet' => [403, '{"error":"x"}', [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'redirect' => [302, '', [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'not found' => [404, '{"error":"x"}', [JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar', false]];
        yield 'not allowed' => [405, '{"error":"x"}', [JobOutcome::NEEDS_STAFF, 'registrar_refused', false]];
        yield 'other 4xx' => [409, '{"error":"x"}', [JobOutcome::NEEDS_STAFF, 'registrar_refused', false]];
        yield 'rate limited' => [429, '{"error":"x"}', [JobOutcome::RETRY, 'rate_limited', false]];
        yield 'server error' => [503, '{"error":"x"}', [JobOutcome::RETRY, 'provider_error', false]];
    }

    /** @param array{string, ?string, bool} $expected */
    #[DataProvider('replies')]
    public function testTheStatusAndShapeAloneDecide(int $status, string $body, array $expected): void
    {
        $this->transport->expectRaw('POST', self::PATH, $status, $body);

        self::assertOutcome($expected, $this->change(), 'PV-215');
    }

    public function testATransportFailureIsRetried(): void
    {
        $this->transport->expectFailure('POST', self::PATH);

        self::assertOutcome([JobOutcome::RETRY, 'transport', false], $this->change(), 'PV-216: setting the same list twice is harmless');
    }

    public function testWritesOffSendsNothingAndLoadsNoCredential(): void
    {
        self::assertOutcome([JobOutcome::NEEDS_STAFF, 'writes_disabled', false], $this->registrar(false)->changeNameServers('example.com.ng', self::HOSTS));
        self::assertSame([], $this->transport->sent);
        self::assertSame(0, $this->credentials->loads);
    }

    public function testAMissingCredentialGoesToStaff(): void
    {
        $this->credentials = new StaticCredentialSource([]);

        self::assertOutcome([JobOutcome::NEEDS_STAFF, 'credential_missing', false], $this->change());
        self::assertSame([], $this->transport->sent);
    }
}
