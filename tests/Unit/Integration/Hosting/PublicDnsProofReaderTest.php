<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Hosting;

use PaxofiCloud\Integration\Hosting\Dns\PublicDnsProofReader;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderRequest;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;
use PaxofiCloud\Integration\Provider\Http\TransportFailure;
use PaxofiCloud\Integration\Provider\ProviderCredential;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-HOSTING.md HO-8, HO-29, H-16: both public resolvers must show our exact value. */
final class PublicDnsProofReaderTest extends TestCase
{
    private const string NAME = '_paxoficloud.shop-test.com';
    private const string VALUE = 'paxoficloud-verify=0123456789abcdef0123456789abcdef';
    private const string QUOTED = '{"Status":0,"Answer":[{"name":"x","type":16,"TTL":60,"data":"\"v=spf1 -all\""},{"name":"x","type":16,"TTL":60,"data":"\"' . self::VALUE . '\""}]}';
    private const string PLAIN = '{"Status":0,"Answer":[{"name":"x.","type":16,"TTL":60,"data":"' . self::VALUE . '"}]}';

    #[DataProvider('answers')]
    public function testWhatTheTwoAnswersMean(?bool $expected, ?string $first, ?string $second): void
    {
        /** @var \ArrayObject<int, string> $asked */
        $asked = new \ArrayObject();
        $reader = new PublicDnsProofReader(static fn (ProviderEndpoint $endpoint): ProviderTransport => new class ($endpoint->host === 'cloudflare-dns.com' ? $first : $second, $asked) implements ProviderTransport {
            /** @param \ArrayObject<int, string> $asked */
            public function __construct(private ?string $body, private \ArrayObject $asked)
            {
            }

            public function send(string $baseUrl, ProviderRequest $request, ProviderCredential $credential): ProviderResponse
            {
                $this->asked->append($baseUrl . $request->path . '?' . http_build_query($request->query));

                return $this->body === null ? throw new TransportFailure('timeout') : new ProviderResponse(200, [], $this->body);
            }
        });
        self::assertSame($expected, $reader->shows(self::NAME, self::VALUE));
        self::assertSame('https://cloudflare-dns.com/dns-query?name=_paxoficloud.shop-test.com&type=TXT', $asked->getArrayCopy()[0] ?? null);
    }

    /** @return iterable<string, array{?bool, ?string, ?string}> */
    public static function answers(): iterable
    {
        yield 'both show it' => [true, self::QUOTED, self::PLAIN];
        yield 'one has the old answer' => [false, self::QUOTED, '{"Status":3}'];
        yield 'no record' => [false, '{"Status":0}', self::PLAIN];
        yield 'one does not answer' => [null, self::QUOTED, null];
        yield 'one had a failure' => [null, '{"Status":2}', self::PLAIN];
        yield 'not the shape we know' => [null, '<html>', self::PLAIN];
        yield 'more text than our value' => [false, str_replace('cdef"', 'cdef0"', self::PLAIN), self::PLAIN];
        yield 'another record type' => [false, str_replace('16', '5', self::PLAIN), self::PLAIN];
    }
}
