<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Provider\Http;

use PaxofiCloud\Integration\Provider\Http\HostResolver;
use PaxofiCloud\Integration\Provider\Http\TlsReachability;
use PHPUnit\Framework\TestCase;

/** Check now never connects anywhere but a public address (THREAT-MODEL-SERVICE-STATUS.md SS-7, SS-T3). */
final class TlsReachabilityTest extends TestCase
{
    /** @param list<string> $addresses */
    private function reachability(array $addresses): TlsReachability
    {
        return new TlsReachability(new class ($addresses) implements HostResolver {
            /** @param list<string> $addresses */
            public function __construct(private array $addresses)
            {
            }

            public function resolve(string $host): array
            {
                return $this->addresses;
            }
        }, 0.5, 1);
    }

    public function testAHostThatDoesNotResolveIsReportedAsDns(): void
    {
        $result = $this->reachability([])->reach('api.example.com');

        self::assertFalse($result->reachable);
        self::assertSame('dns', $result->reason);
    }

    public function testAnyNonPublicAddressIsRefusedBeforeConnecting(): void
    {
        foreach ([['127.0.0.1'], ['93.184.216.34', '10.0.0.5'], ['169.254.169.254'], ['::1'], ['100.64.0.1']] as $addresses) {
            $result = $this->reachability($addresses)->reach('api.example.com');

            self::assertFalse($result->reachable);
            self::assertSame('non_public', $result->reason, implode(',', $addresses));
        }
    }
}
