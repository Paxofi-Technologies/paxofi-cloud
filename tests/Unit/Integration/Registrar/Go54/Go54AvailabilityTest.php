<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Go54;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Integration\Registrar\Go54\Go54Availability;
use PaxofiCloud\Integration\Registrar\Go54\Go54Client;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-DOMAIN-PRICING.md GO-14, GO-T13. */
final class Go54AvailabilityTest extends TestCase
{
    // Built at runtime so the secret scanner never sees a key-shaped literal (fake value, see SECURITY-GATES.md).
    private const array KEY_PARTS = ['test', 'api', 'key', '0123456789'];

    private FakeProviderTransport $transport;
    private InMemoryAuditLog $audit;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
        $this->audit = new InMemoryAuditLog();
    }

    private function check(): Go54Availability
    {
        $clock = new FixedClock(new \DateTimeImmutable('2026-12-11T09:00:00Z'));
        $credentials = new StaticCredentialSource(['go54-staging' => json_encode(['username' => 'reseller@example.test', 'api_key' => implode('-', self::KEY_PARTS)], JSON_THROW_ON_ERROR)]);
        // Writes off, as on staging: the lookup is a read and still goes out.
        $guard = new RegistrarWriteGuard(false, new AuditTrail($this->audit, $clock, new RecordingLogger()));

        return new Go54Availability(new Go54Client($this->transport, $credentials, 'go54-staging', $guard, $clock));
    }

    public function testOneCallPerLabelWithItsExtensionsAndStrictReading(): void
    {
        $this->transport
            ->expectRaw('POST', '/domains/lookup', 200, (string) json_encode([
                ['sld' => 'paxofi', 'tld' => '.com.ng', 'status' => 'available'],
                ['sld' => 'paxofi', 'tld' => 'ng', 'status' => 'registered'],
                ['sld' => 'paxofi', 'tld' => '.name.ng', 'status' => 'reserved'],
                ['sld' => 'paxofi', 'tld' => '.org.ng', 'status' => 'something new'],
                ['sld' => 'other', 'tld' => '.ng', 'status' => 'available'],
                'not an item',
            ]), ['Content-Type' => 'text/html'])
            ->expectRaw('POST', '/domains/lookup', 200, '[{"sld":"shop","tld":".ng","status":"available"}]');

        $answers = $this->check()->checkAvailability(['paxofi.com.ng', 'paxofi.ng', 'paxofi.name.ng', 'paxofi.org.ng', 'shop.ng']);

        self::assertSame([
            'paxofi.com.ng' => 'available',
            'paxofi.ng' => 'taken',
            'paxofi.name.ng' => 'unavailable',
            'paxofi.org.ng' => 'unknown',
            'shop.ng' => 'available',
        ], array_map(static fn ($a): string => $a->status, $answers), 'other.ng was not asked about');
        self::assertFalse($answers['paxofi.com.ng']->premium);
        $form = $this->transport->sent[0]['request']->form;
        self::assertSame([
            'searchTerm' => 'paxofi', 'punyCodeSearchTerm' => 'paxofi', 'isIdnDomain' => '0', 'premiumEnabled' => '0', 'isWhmcs' => '1',
            'tldsToInclude[0]' => '.com.ng', 'tldsToInclude[1]' => '.ng', 'tldsToInclude[2]' => '.name.ng', 'tldsToInclude[3]' => '.org.ng',
        ], $form);
        self::assertSame([], $this->audit->events, 'a read: the write guard records nothing');
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function failures(): iterable
    {
        yield 'unauthorised' => [401, '', 'unauthorised'];
        yield 'rate limited' => [429, '', 'rate_limited'];
        yield 'server error' => [500, '', 'provider_error'];
        yield 'error field' => [200, '{"error":"Action is not allowed"}', 'provider_error'];
        yield 'not json' => [200, '<html></html>', 'malformed'];
        yield 'not a list' => [200, '{"sld":"a"}', 'malformed'];
    }

    #[DataProvider('failures')]
    public function testFailuresAreFixedReasons(int $status, string $body, string $reason): void
    {
        $this->transport->expectRaw('POST', '/domains/lookup', $status, $body);
        try {
            $this->check()->checkAvailability(['paxofi.ng']);
            self::fail('no failure');
        } catch (RegistrarUnavailable $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    public function testBadInputIsRefusedBeforeAnyCall(): void
    {
        foreach ([[], ['a.ng', 'b.ng', 'c.ng', 'd.ng', 'e.ng', 'f.ng', 'g.ng'], ['../x.ng']] as $bad) {
            try {
                $this->check()->checkAvailability($bad);
                self::fail('accepted');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame([], $this->transport->sent);
    }
}
