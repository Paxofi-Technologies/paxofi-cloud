<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Hosting;

use PaxofiCloud\Integration\Dns\Simulated\SimulatedPublicNameServers;
use PaxofiCloud\Integration\Hosting\Dns\PublicNameServerReader;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderRequest;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;
use PaxofiCloud\Integration\Provider\Http\TransportFailure;
use PaxofiCloud\Integration\Provider\ProviderCredential;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-408 (PV-T177): which name servers a domain registered elsewhere uses. */
final class PublicNameServerReaderTest extends TestCase
{
    /** @param array<string, ?string> $bodies resolver => body, null for no answer */
    private static function reader(array $bodies): PublicNameServerReader
    {
        return new PublicNameServerReader(static fn (ProviderEndpoint $endpoint): ProviderTransport => new class ($bodies[$endpoint->host] ?? null) implements ProviderTransport {
            public function __construct(private ?string $body)
            {
            }

            public function send(string $baseUrl, ProviderRequest $request, ProviderCredential $credential): ProviderResponse
            {
                return $this->body === null || ($request->query['type'] ?? null) !== 'NS' ? throw new TransportFailure('timeout') : new ProviderResponse(200, [], $this->body);
            }
        });
    }

    /** @return iterable<string, array{?bool, ?string, ?string}> */
    public static function answers(): iterable
    {
        $ours = '{"Status":0,"Answer":[{"type":2,"data":"NS1.Paxofi.Cloud."},{"type":2,"data":"ns2.paxofi.cloud."}]}';
        $theirs = '{"Status":0,"Answer":[{"type":2,"data":"ns1.other.test."},{"type":16,"data":"ns1.paxofi.cloud"}]}';
        yield 'both see ours' => [true, $ours, $ours];
        yield 'one sees ours already' => [true, $theirs, $ours];
        yield 'neither does' => [false, $theirs, $theirs];
        yield 'no such domain' => [false, '{"Status":3}', '{"Status":3}'];
        yield 'one does not answer' => [null, $theirs, null];
        yield 'nobody answers' => [null, null, null];
    }

    #[DataProvider('answers')]
    public function testTwoResolversDecide(?bool $expected, ?string $cloudflare, ?string $google): void
    {
        self::assertSame($expected, self::reader(['cloudflare-dns.com' => $cloudflare, 'dns.google' => $google])->usesOurs('shop.com'));
    }

    public function testTestDomainsAnswerWithoutTheInternetExceptInProduction(): void
    {
        $servers = new SimulatedPublicNameServers('staging', self::reader([]));
        self::assertSame([true, false, null], [$servers->usesOurs('simulate-verified-shop.com'), $servers->usesOurs('simulate-verified-away.com'), $servers->usesOurs('shop.com')]);
        $this->expectException(\LogicException::class);
        new SimulatedPublicNameServers('production', self::reader([]));
    }
}
