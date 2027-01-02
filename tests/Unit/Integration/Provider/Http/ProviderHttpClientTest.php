<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Provider\Http;

use PaxofiCloud\Integration\Provider\Http\HostResolver;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderHttpClient;
use PaxofiCloud\Integration\Provider\Http\ProviderRequest;
use PaxofiCloud\Integration\Provider\Http\TransportFailure;
use PaxofiCloud\Integration\Provider\ProviderCredential;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** SRS SEC-012; threat model V-02, V-15 (ProviderHttpClientTlsTest / ProviderHttpClientAllowlistTest). */
final class ProviderHttpClientTest extends TestCase
{
    private const string BASE = 'https://api.example.com/v1';
    private const string SECRET = 'test-token-not-real-0123456789';

    /** @return iterable<string, array{string}> */
    public static function rejectedBaseUrls(): iterable
    {
        yield 'plain http' => ['http://api.example.com/v1'];
        yield 'IPv4 literal' => ['https://10.0.0.5/v1'];
        yield 'IPv6 literal' => ['https://[::1]/v1'];
        yield 'explicit port' => ['https://api.example.com:8443/v1'];
        yield 'credentials in URL' => ['https://user:pass@api.example.com/v1'];
        yield 'query' => ['https://api.example.com/v1?x=1'];
        yield 'single-label host' => ['https://localhost/v1'];
        yield 'traversal prefix' => ['https://api.example.com/../v1'];
        yield 'dot segment' => ['https://api.example.com/v1/.hidden'];
        yield 'double dot inside' => ['https://api.example.com/a..b'];
    }

    #[DataProvider('rejectedBaseUrls')]
    public function testEndpointRejectsUnsafeBaseUrls(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ProviderEndpoint($url);
    }

    /** @return iterable<string, array{int}> */
    public static function rejectedPorts(): iterable
    {
        yield 'cPanel' => [2083];
        yield 'alternative https' => [8443];
        yield 'plain http' => [80];
        yield 'zero' => [0];
    }

    #[DataProvider('rejectedPorts')]
    public function testEndpointRefusesEveryPortButTheDefaultAndWhms(int $port): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ProviderEndpoint(self::BASE, port: $port);
    }

    public function testAPrivateNetworkEndpointKeepsTheDefaultPort(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ProviderEndpoint('https://pdns-api.internal.example.com', privateNetwork: true, port: ProviderEndpoint::WHM_PORT);
    }

    public function testWhmsPortGoesIntoTheUrlAndThePinning(): void
    {
        $endpoint = new ProviderEndpoint('https://web1.example.com', 'Authorization', 'whm', port: ProviderEndpoint::WHM_PORT);
        $options = $this->client(['8.8.8.8'])->curlOptions($endpoint, ProviderRequest::get('/json-api/version'), $this->credential(), ['8.8.8.8']);

        self::assertSame('https://web1.example.com:2087/json-api/version', $options[CURLOPT_URL]);
        self::assertSame(['web1.example.com:2087:8.8.8.8'], $options[CURLOPT_RESOLVE]);
        self::assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        self::assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
    }

    public function testEndpointAcceptsADottedMixedCasePrefixLikeGo54s(): void
    {
        $endpoint = new ProviderEndpoint('https://whogohost.com/host/modules/addons/DomainsReseller/api/index.php', 'token', '');
        self::assertSame('whogohost.com', $endpoint->host);
        self::assertSame('https://whogohost.com/host/modules/addons/DomainsReseller/api/index.php/billing/credits', $endpoint->url('/billing/credits', []));
    }

    public function testEndpointBuildsUrlsWithEncodedQuery(): void
    {
        $endpoint = new ProviderEndpoint(self::BASE);

        self::assertSame(
            'https://api.example.com/v1/servers?label_selector=paxo-svc%3D%3D42%2Cpaxo-env%3D%3Dprod',
            $endpoint->url('/servers', ['label_selector' => 'paxo-svc==42,paxo-env==prod']),
        );
    }

    /** @return iterable<string, array{string, bool}> */
    public static function addresses(): iterable
    {
        yield 'public IPv4' => ['8.8.8.8', true];
        yield 'public IPv6' => ['2606:4700::1111', true];
        yield 'RFC 1918' => ['10.0.0.1', false];
        yield 'loopback' => ['127.0.0.1', false];
        yield 'cloud metadata' => ['169.254.169.254', false];
        yield 'CGNAT' => ['100.64.1.1', false];
        yield 'TEST-NET-1' => ['192.0.2.1', false];
        yield 'TEST-NET-3' => ['203.0.113.5', false];
        yield 'benchmarking' => ['198.18.0.1', false];
        yield 'IETF protocol assignments' => ['192.0.0.8', false];
        yield 'multicast' => ['224.0.0.1', false];
        yield 'reserved 240/4' => ['240.0.0.1', false];
        yield 'unspecified' => ['0.0.0.0', false];
        yield 'IPv6 loopback' => ['::1', false];
        yield 'IPv6 ULA' => ['fd00::1', false];
        yield 'IPv6 link-local' => ['fe80::1', false];
        yield 'IPv6 documentation' => ['2001:db8::1', false];
        yield 'IPv4-mapped private' => ['::ffff:10.0.0.1', false];
        yield 'NAT64 prefix' => ['64:ff9b::a00:1', false];
    }

    #[DataProvider('addresses')]
    public function testOnlyPublicAddressesAreAllowed(string $ip, bool $public): void
    {
        self::assertSame($public, ProviderHttpClient::isPublicAddress($ip));
    }

    public function testRefusesAHostThatResolvesToAnyPrivateAddress(): void
    {
        $client = $this->client(['8.8.8.8', '10.0.0.7']);

        $this->expectException(TransportFailure::class);
        $this->expectExceptionMessage('non-public address');
        $client->vettedAddresses('api.example.com');
    }

    public function testRefusesAHostThatDoesNotResolve(): void
    {
        $this->expectException(TransportFailure::class);

        $this->client([])->vettedAddresses('api.example.com');
    }

    public function testRefusesNonAllowlistedBaseUrlBeforeResolvingOrConnecting(): void
    {
        $resolver = new RecordingResolver(['8.8.8.8']);
        $client = new ProviderHttpClient([new ProviderEndpoint(self::BASE)], $resolver);

        try {
            $client->send('https://evil.example.net/v1', ProviderRequest::get('/servers'), $this->credential());
            self::fail('Expected TransportFailure');
        } catch (TransportFailure $e) {
            self::assertStringContainsString('not allow-listed', $e->getMessage());
            self::assertSame([], $resolver->calls);
        }
    }

    public function testSendRefusesPrivateResolutionWithoutConnecting(): void
    {
        $this->expectException(TransportFailure::class);
        $this->expectExceptionMessage('non-public address');

        $this->client(['169.254.169.254'])->send(self::BASE, ProviderRequest::get('/servers'), $this->credential());
    }

    public function testHeadRequestsNeverReadABody(): void
    {
        $options = $this->client(['8.8.8.8'])->curlOptions(new ProviderEndpoint(self::BASE), ProviderRequest::head('/domain/x'), $this->credential(), ['8.8.8.8']);

        self::assertSame('HEAD', $options[CURLOPT_CUSTOMREQUEST]);
        self::assertTrue($options[CURLOPT_NOBODY] ?? false);
        self::assertArrayNotHasKey(CURLOPT_NOBODY, $this->client(['8.8.8.8'])->curlOptions(new ProviderEndpoint(self::BASE), ProviderRequest::get('/x'), $this->credential(), ['8.8.8.8']));
    }

    public function testCurlOptionsEnforceTlsNoRedirectsPinningAndNoProxy(): void
    {
        $client = $this->client(['8.8.8.8']);
        $options = $client->curlOptions(new ProviderEndpoint(self::BASE), ProviderRequest::get('/actions/1'), $this->credential(), ['8.8.8.8', '2606:4700::1111']);

        self::assertSame('https://api.example.com/v1/actions/1', $options[CURLOPT_URL]);
        self::assertSame('https', $options[CURLOPT_PROTOCOLS_STR]);
        self::assertSame('https', $options[CURLOPT_REDIR_PROTOCOLS_STR]);
        self::assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        self::assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        self::assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
        self::assertSame(CURL_SSLVERSION_TLSv1_2, $options[CURLOPT_SSLVERSION]);
        self::assertSame(['api.example.com:443:8.8.8.8,[2606:4700::1111]'], $options[CURLOPT_RESOLVE]);
        self::assertSame('', $options[CURLOPT_PROXY]);
        self::assertSame('*', $options[CURLOPT_NOPROXY]);
        self::assertSame(3_000, $options[CURLOPT_CONNECTTIMEOUT_MS]);
        self::assertSame(10_000, $options[CURLOPT_TIMEOUT_MS]);
        self::assertArrayNotHasKey(CURLOPT_POSTFIELDS, $options, 'GET requests carry no body');
        self::assertIsArray($options[CURLOPT_HTTPHEADER]);
        self::assertContains('Authorization: Bearer ' . self::SECRET, $options[CURLOPT_HTTPHEADER]);
    }

    public function testJsonBodyIsEncodedWithContentType(): void
    {
        $options = $this->client(['8.8.8.8'])->curlOptions(
            new ProviderEndpoint(self::BASE),
            ProviderRequest::post('/servers', ['name' => 'paxo-svc-42', 'labels' => ['paxo-svc' => '42']]),
            $this->credential(),
            ['8.8.8.8'],
        );

        self::assertSame('{"name":"paxo-svc-42","labels":{"paxo-svc":"42"}}', $options[CURLOPT_POSTFIELDS]);
        self::assertIsArray($options[CURLOPT_HTTPHEADER]);
        self::assertContains('Content-Type: application/json', $options[CURLOPT_HTTPHEADER]);
        self::assertSame('POST', $options[CURLOPT_CUSTOMREQUEST]);
    }

    public function testFormBodyIsUrlEncodedAndTheAcceptTypeFollowsTheEndpoint(): void
    {
        $options = $this->client(['8.8.8.8'])->curlOptions(
            new ProviderEndpoint('https://api.example.com', 'X-Client', '', 'application/xml'),
            ProviderRequest::postForm('/xml.response', ['ApiUser' => 'a b', 'Command' => 'namecheap.users.getPricing']),
            $this->credential(),
            ['8.8.8.8'],
        );

        self::assertSame('https://api.example.com/xml.response', $options[CURLOPT_URL], 'credentials never go in the URL');
        self::assertSame('ApiUser=a%20b&Command=namecheap.users.getPricing', $options[CURLOPT_POSTFIELDS]);
        self::assertIsArray($options[CURLOPT_HTTPHEADER]);
        self::assertContains('Content-Type: application/x-www-form-urlencoded', $options[CURLOPT_HTTPHEADER]);
        self::assertContains('Accept: application/xml', $options[CURLOPT_HTTPHEADER]);
        self::assertNotContains('Accept: application/json', $options[CURLOPT_HTTPHEADER]);
    }

    public function testConnectionFailuresBecomeTransportFailuresWithoutLeakingTheToken(): void
    {
        // 8.8.8.8:443 either refuses/times out (no egress) or answers with a
        // certificate for another name; both must fail closed.
        $client = new ProviderHttpClient([new ProviderEndpoint(self::BASE)], new RecordingResolver(['8.8.8.8']), 300, 1_000);

        try {
            $client->send(self::BASE, ProviderRequest::get('/servers'), $this->credential());
            self::fail('Expected TransportFailure');
        } catch (TransportFailure $e) {
            self::assertStringContainsString('curl error', $e->getMessage());
            self::assertStringNotContainsString(self::SECRET, $e->getMessage());
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function privateNetworkAddresses(): iterable
    {
        yield '10/8' => ['10.0.0.1', true];
        yield '172.16/12' => ['172.31.255.1', true];
        yield '192.168/16' => ['192.168.10.2', true];
        yield 'IPv6 ULA' => ['fd12:3456::1', true];
        yield 'public IPv4' => ['8.8.8.8', false];
        yield 'public IPv6' => ['2606:4700::1111', false];
        yield 'just outside 172.16/12' => ['172.32.0.1', false];
        yield 'loopback' => ['127.0.0.1', false];
        yield 'IPv6 loopback' => ['::1', false];
        yield 'cloud metadata' => ['169.254.169.254', false];
        yield 'CGNAT' => ['100.64.1.1', false];
        yield 'IPv4-mapped private' => ['::ffff:10.0.0.1', false];
        yield 'not an address' => ['pdns.internal', false];
    }

    #[DataProvider('privateNetworkAddresses')]
    public function testAPrivateNetworkEndpointAcceptsOnlyPrivateRanges(string $ip, bool $private): void
    {
        self::assertSame($private, ProviderHttpClient::isPrivateNetworkAddress($ip));
    }

    public function testAPrivateNetworkEndpointRefusesAHostThatResolvesToAnyPublicAddress(): void
    {
        // DM-17: a DNS answer can never send the PowerDNS key to the internet.
        $client = $this->client(['10.0.0.7', '8.8.8.8']);

        $this->expectException(TransportFailure::class);
        $this->expectExceptionMessage('outside the private network');
        $client->vettedAddresses('pdns-api.internal.example.com', true);
    }

    public function testAPrivateNetworkEndpointResolvesPrivateAddressesAndAPublicOneStillRefusesThem(): void
    {
        self::assertSame(['10.0.0.7'], $this->client(['10.0.0.7'])->vettedAddresses('pdns-api.internal.example.com', true));

        $this->expectException(TransportFailure::class);
        $this->client(['10.0.0.7'])->vettedAddresses('api.example.com');
    }

    public function testOnlyAPrivateNetworkEndpointMayNameACaFileAndItKeepsVerificationOn(): void
    {
        $endpoint = new ProviderEndpoint('https://pdns-api.internal.example.com/api/v1', 'X-API-Key', '', 'application/json', true, '/etc/paxoficloud/dns-ca.pem');
        $options = $this->client(['10.0.0.7'])->curlOptions($endpoint, ProviderRequest::get('/servers'), $this->credential(), ['10.0.0.7']);

        self::assertSame('/etc/paxoficloud/dns-ca.pem', $options[CURLOPT_CAINFO]);
        self::assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        self::assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
        self::assertSame(['pdns-api.internal.example.com:443:10.0.0.7'], $options[CURLOPT_RESOLVE]);
        self::assertArrayNotHasKey(CURLOPT_CAINFO, $this->client(['8.8.8.8'])->curlOptions(new ProviderEndpoint(self::BASE), ProviderRequest::get('/x'), $this->credential(), ['8.8.8.8']));

        foreach ([[false, '/etc/paxoficloud/dns-ca.pem'], [true, 'dns-ca.pem'], [true, '/etc/../dns-ca.pem'], [true, '/etc/paxoficloud/dns-ca.key']] as [$private, $file]) {
            try {
                new ProviderEndpoint('https://pdns-api.internal.example.com/api/v1', 'X-API-Key', '', 'application/json', $private, $file);
                self::fail('CA file accepted: ' . $file);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAPatchCarriesItsJsonBody(): void
    {
        $options = $this->client(['8.8.8.8'])->curlOptions(new ProviderEndpoint(self::BASE), ProviderRequest::patch('/zones/example.com', ['rrsets' => []]), $this->credential(), ['8.8.8.8']);

        self::assertSame('PATCH', $options[CURLOPT_CUSTOMREQUEST]);
        self::assertSame('{"rrsets":[]}', $options[CURLOPT_POSTFIELDS]);
    }

    public function testRejectsUnsafeLimits(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ProviderHttpClient([new ProviderEndpoint(self::BASE)], new RecordingResolver([]), 3_000, 120_000);
    }

    /** @param list<string> $addresses */
    private function client(array $addresses): ProviderHttpClient
    {
        return new ProviderHttpClient([new ProviderEndpoint(self::BASE)], new RecordingResolver($addresses));
    }

    private function credential(): ProviderCredential
    {
        return new ProviderCredential('test', self::SECRET);
    }
}

final class RecordingResolver implements HostResolver
{
    /** @var list<string> */
    public array $calls = [];

    /** @param list<string> $addresses */
    public function __construct(private readonly array $addresses)
    {
    }

    public function resolve(string $host): array
    {
        $this->calls[] = $host;

        return $this->addresses;
    }
}
