<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Namecheap;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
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

/** THREAT-MODEL-PROVISIONING.md §4.26, PV-211 to PV-213, PV-216; PV-T112. */
final class NamecheapNameServerTest extends TestCase
{
    private const string API_KEY = 'nc0a1b2c3d4e5f60718293a4b5c6d7e8f'; // gitleaks:allow (fake test key)
    private const string PATH = '/xml.response';
    private const array CREDENTIAL_FIELDS = ['ApiUser', 'ApiKey', 'UserName', 'ClientIp'];
    private const array HOSTS = ['ns1.host.net', 'ns2.host.net', 'ns3.host.net'];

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
        $guard = new RegistrarWriteGuard($writes, new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-15T09:00:00Z')), new RecordingLogger()));

        return new NamecheapRegistrar(new NamecheapClient($this->transport, $this->credentials, 'namecheap-production', NamecheapEnvironment::Live, $guard));
    }

    private static function ok(string $domain = 'example.com', string $updated = 'true'): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><ApiResponse Status="OK" xmlns="http://api.namecheap.com/xml.response"><Errors /><Warnings /><CommandResponse>'
            . '<DomainDNSSetCustomResult Domain="' . $domain . '" Updated="' . $updated . '" /></CommandResponse></ApiResponse>';
    }

    private static function error(string $number): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><ApiResponse Status="ERROR" xmlns="http://api.namecheap.com/xml.response"><Errors><Error Number="'
            . $number . '">Some text we never read</Error></Errors></ApiResponse>';
    }

    /** @param array{string, ?string, bool} $expected */
    private static function assertOutcome(array $expected, JobOutcome $outcome, string $message = ''): void
    {
        self::assertSame($expected, [$outcome->result, $outcome->code, $outcome->uncertain], $message);
    }

    /** @return array<array-key, mixed> the form without the credential fields */
    private function sentParameters(): array
    {
        $form = $this->transport->sent[0]['request']->form ?? [];

        return array_diff_key($form, array_flip(self::CREDENTIAL_FIELDS));
    }

    public function testSetsTheHostsWithSldAndTldAndNothingElse(): void
    {
        $this->transport->expectRaw('POST', self::PATH, 200, self::ok());

        $outcome = $this->registrar()->changeNameServers('example.com', self::HOSTS);

        self::assertOutcome([JobOutcome::SUCCEEDED, null, false], $outcome);
        // PV-212, PV-T112: the SLD, the TLD and the comma-joined hosts; nothing else.
        self::assertSame([
            'Command' => 'namecheap.domains.dns.setCustom',
            'SLD' => 'example',
            'TLD' => 'com',
            'Nameservers' => 'ns1.host.net,ns2.host.net,ns3.host.net',
        ], $this->sentParameters());
        $this->transport->assertScriptConsumed();
    }

    public function testAMultiLabelSuffixGoesWhollyInTheTld(): void
    {
        $this->transport->expectRaw('POST', self::PATH, 200, self::ok('example.com.ng'));

        $outcome = $this->registrar()->changeNameServers('example.com.ng', ['ns1.host.net', 'ns2.host.net']);

        self::assertOutcome([JobOutcome::SUCCEEDED, null, false], $outcome);
        self::assertSame(['example', 'com.ng'], [$this->sentParameters()['SLD'] ?? null, $this->sentParameters()['TLD'] ?? null]);
    }

    public function testTheReplyDomainIsComparedWithoutCase(): void
    {
        $this->transport->expectRaw('POST', self::PATH, 200, self::ok('Example.COM'));

        self::assertOutcome([JobOutcome::SUCCEEDED, null, false], $this->registrar()->changeNameServers('example.com', self::HOSTS));
    }

    public function testNotUpdatedGoesToStaff(): void
    {
        $this->transport->expectRaw('POST', self::PATH, 200, self::ok('example.com', 'false'));

        self::assertOutcome([JobOutcome::NEEDS_STAFF, 'registrar_refused', false], $this->registrar()->changeNameServers('example.com', self::HOSTS), 'PV-213');
    }

    public function testAReplyForAnotherDomainOrUnreadableIsRetried(): void
    {
        $this->transport->expectRaw('POST', self::PATH, 200, self::ok('other.com'));
        self::assertOutcome([JobOutcome::RETRY, 'provider_error', false], $this->registrar()->changeNameServers('example.com', self::HOSTS), 'PV-213: never believed for another name');

        $this->transport->expectRaw('POST', self::PATH, 200, 'not xml');
        self::assertOutcome([JobOutcome::RETRY, 'provider_error', false], $this->registrar()->changeNameServers('example.com', self::HOSTS));
    }

    /** @return iterable<string, array{string, array{string, ?string, bool}}> */
    public static function errors(): iterable
    {
        yield 'credential (NC-8)' => ['1011102', [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'domain not found' => ['2019166', [JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar', false]];
        yield 'not in our account' => ['2016166', [JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar', false]];
        yield 'edit not supported' => ['2030166', [JobOutcome::NEEDS_STAFF, 'registrar_refused', false]];
        yield 'registry refused the hosts' => ['3031510', [JobOutcome::FAILED, 'nameservers_refused', false]];
        yield 'enom unknown' => ['3050900', [JobOutcome::RETRY, 'provider_error', false]];
        yield 'processing' => ['4022288', [JobOutcome::RETRY, 'provider_error', false]];
        yield 'anything else' => ['9999999', [JobOutcome::RETRY, 'provider_error', false]];
    }

    /** @param array{string, ?string, bool} $expected */
    #[DataProvider('errors')]
    public function testErrorNumbersAloneDecide(string $number, array $expected): void
    {
        $this->transport->expectRaw('POST', self::PATH, 200, self::error($number));

        self::assertOutcome($expected, $this->registrar()->changeNameServers('example.com', self::HOSTS), 'PV-213');
    }

    /** @return iterable<string, array{int, array{string, ?string, bool}}> */
    public static function statuses(): iterable
    {
        yield 'redirect' => [302, [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'forbidden' => [403, [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false]];
        yield 'rate limited' => [429, [JobOutcome::RETRY, 'rate_limited', false]];
        yield 'server error' => [503, [JobOutcome::RETRY, 'provider_error', false]];
    }

    /** @param array{string, ?string, bool} $expected */
    #[DataProvider('statuses')]
    public function testTheHttpStatusDecidesFirst(int $status, array $expected): void
    {
        $this->transport->expectRaw('POST', self::PATH, $status, self::ok());

        self::assertOutcome($expected, $this->registrar()->changeNameServers('example.com', self::HOSTS), 'PV-213');
    }

    public function testATransportFailureIsRetried(): void
    {
        $this->transport->expectFailure('POST', self::PATH);

        self::assertOutcome([JobOutcome::RETRY, 'transport', false], $this->registrar()->changeNameServers('example.com', self::HOSTS), 'PV-216: setting the same list twice is harmless');
    }

    public function testWritesOffSendsNothingAndLoadsNoCredential(): void
    {
        self::assertOutcome([JobOutcome::NEEDS_STAFF, 'writes_disabled', false], $this->registrar(false)->changeNameServers('example.com', self::HOSTS));
        self::assertSame([], $this->transport->sent);
        self::assertSame(0, $this->credentials->loads);
    }

    public function testAMissingCredentialGoesToStaff(): void
    {
        $this->credentials = new StaticCredentialSource([]);

        self::assertOutcome([JobOutcome::NEEDS_STAFF, 'credential_missing', false], $this->registrar()->changeNameServers('example.com', self::HOSTS));
        self::assertSame([], $this->transport->sent);
    }
}
