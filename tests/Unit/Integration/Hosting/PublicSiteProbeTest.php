<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Hosting;

use PaxofiCloud\Integration\Hosting\Dns\PublicDnsQuery;
use PaxofiCloud\Integration\Hosting\PublicSiteProbe;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderRequest;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;
use PaxofiCloud\Integration\Provider\Http\TransportFailure;
use PaxofiCloud\Integration\Provider\ProviderCredential;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-HOSTING.md HO-20, HO-21, HO-37. */
final class PublicSiteProbeTest extends TestCase
{
    /** @param array<string, ?string> $bodies "host type" => body, null for no answer */
    private static function probe(array $bodies): PublicSiteProbe
    {
        return new PublicSiteProbe(new PublicDnsQuery(static fn (ProviderEndpoint $endpoint): ProviderTransport => new class ($endpoint->host, $bodies) implements ProviderTransport {
            /** @param array<string, ?string> $bodies */
            public function __construct(private string $host, private array $bodies)
            {
            }

            public function send(string $baseUrl, ProviderRequest $request, ProviderCredential $credential): ProviderResponse
            {
                $type = $request->query['type'] ?? '';
                $body = $this->bodies[$this->host . ' ' . (is_string($type) ? $type : '')] ?? null;

                return $body === null ? throw new TransportFailure('timeout') : new ProviderResponse(200, [], $body);
            }
        }));
    }

    /** @return iterable<string, array{list<string>|null, array<string, ?string>}> */
    public static function answers(): iterable
    {
        $a = '{"Status":0,"Answer":[{"type":5,"data":"other.test."},{"type":1,"data":"203.0.113.10"},{"type":1,"data":"<b>"}]}';
        $six = '{"Status":0,"Answer":[{"type":28,"data":"2001:db8::1"}]}';
        yield 'both kinds' => [['203.0.113.10', '2001:db8::1'], ['cloudflare-dns.com A' => $a, 'cloudflare-dns.com AAAA' => $six]];
        yield 'no such name' => [[], ['cloudflare-dns.com A' => '{"Status":3}', 'cloudflare-dns.com AAAA' => '{"Status":3}']];
        yield 'the second resolver answers' => [['203.0.113.10'], ['dns.google A' => $a, 'dns.google AAAA' => '{"Status":0}']];
        yield 'half an answer is no answer' => [null, ['cloudflare-dns.com A' => $a, 'dns.google A' => $a]];
        yield 'nobody answers' => [null, []];
    }

    /**
     * @param list<string>|null $expected
     * @param array<string, ?string> $bodies
     */
    #[DataProvider('answers')]
    public function testTheAddressesOfADomain(?array $expected, array $bodies): void
    {
        self::assertSame($expected, self::probe($bodies)->addresses('shop-test.com'));
    }

    /** H-21: an internal address is refused before any connection. */
    public function testAnAddressThatIsNotPublicIsNeverConnectedTo(): void
    {
        self::assertSame(['unreachable', 'unreachable', 'unreachable'], array_map(static fn (string $ip): string => self::probe([])->certificate('shop-test.com', $ip)->state, ['127.0.0.1', '169.254.169.254', '10.0.0.5']));
    }

    public function testWhatIsKeptOfAVerifiedCertificate(): void
    {
        $until = gmmktime(0, 0, 0, 3, 1, 2027);
        $c = PublicSiteProbe::describe(['validTo_time_t' => $until, 'issuer' => ['O' => "Let's\n Encrypt" . str_repeat('x', 100), 'CN' => 'R1']]);
        self::assertSame(['valid', '2027-03-01', 64], [$c->state, $c->expiresAt?->format('Y-m-d'), strlen((string) $c->issuer)]);
        self::assertStringStartsWith("Let's Encrypt", (string) $c->issuer);
        self::assertNull(PublicSiteProbe::describe(['validTo_time_t' => $until, 'issuer' => ['O' => ['two', 'names']]])->issuer);
        self::assertSame(['not_valid', 'not_valid'], [PublicSiteProbe::describe(false)->state, PublicSiteProbe::describe([])->state]);
    }
}
