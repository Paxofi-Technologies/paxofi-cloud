<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Spaceship;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipClient;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipOperation;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-DOMAIN-PRICING.md SP-8 to SP-10 / SP-T7, SP-T8. */
final class SpaceshipPriceListTest extends TestCase
{
    private const string API_KEY = 'ss-key-0a1b2c3d4e5f60718293'; // gitleaks:allow (fake test key)
    private const string API_SECRET = 'ss-secret-9f8e7d6c5b4a3210'; // gitleaks:allow (fake test secret)
    private const string PATH = '/tlds/pricing';

    private FakeProviderTransport $transport;
    /** @var list<int> */
    private array $pauses = [];

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
    }

    private function client(?string $stored = null): SpaceshipClient
    {
        $credentials = new StaticCredentialSource($stored === '' ? [] : ['spaceship-live' => $stored ?? json_encode(['api_key' => self::API_KEY, 'api_secret' => self::API_SECRET], JSON_THROW_ON_ERROR)]);
        $trail = new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-13T01:30:00Z')), new RecordingLogger());

        return new SpaceshipClient($this->transport, $credentials, 'spaceship-live', new RegistrarWriteGuard(false, $trail), function (int $ms): void {
            $this->pauses[] = $ms;
        });
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private static function page(array $items, int $total): array
    {
        return ['items' => $items, 'total' => $total];
    }

    /** @return list<array<string, mixed>> */
    private static function items(string $prefix, int $count): array
    {
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $items[] = SpaceshipTldParserTest::item($prefix . chr(97 + intdiv($i, 26)) . chr(97 + $i % 26));
        }

        return $items;
    }

    public function testPagesOfTwentyFiveOneAfterAnotherWithThePauseAndTheKeyInHeadersOnly(): void
    {
        $this->transport
            ->expect('GET', self::PATH, 200, self::page(self::items('a', 25), 30), ['take' => 25, 'skip' => 0])
            ->expect('GET', self::PATH, 200, self::page([...self::items('b', 4), ['tld' => 'bad']], 30), ['take' => 25, 'skip' => 25]);

        $list = $this->client()->fetchAll();

        $this->transport->assertScriptConsumed();
        self::assertCount(29, $list->items);
        self::assertSame(['no_register_price' => 1], $list->refused);
        self::assertSame('live', $list->environment, 'SP-10: Spaceship has no sandbox');
        self::assertSame([SpaceshipClient::PAUSE_MS], $this->pauses);
        self::assertSame('spaceship', $this->client()->provider());

        $sent = $this->transport->sent[1];
        self::assertSame(self::API_SECRET, $sent['secret']);
        self::assertSame(['X-API-Key' => self::API_KEY], $sent['request']->headers);
        $url = SpaceshipClient::endpoint()->url($sent['request']->path, $sent['request']->query);
        self::assertSame('https://spaceship.dev/api/v1/tlds/pricing?take=25&skip=25', $url);
        self::assertStringNotContainsString(self::API_KEY, $url);
    }

    public function testAShortPageOrAPageWithNothingNewEndsTheList(): void
    {
        $this->transport->expect('GET', self::PATH, 200, self::page(self::items('a', 3), 900));
        self::assertCount(3, $this->client()->fetchAll()->items, 'a short page ends the list even when total says more');

        $same = self::items('a', 25);
        $this->transport
            ->expect('GET', self::PATH, 200, self::page($same, 900))
            ->expect('GET', self::PATH, 200, self::page($same, 900));
        $list = $this->client()->fetchAll();
        $this->transport->assertScriptConsumed();
        self::assertCount(25, $list->items);
        self::assertSame(['duplicate' => 25], $list->refused, 'SP-T8: a repeated page stops paging');
    }

    public function testATotalAboveTheCapFailsAtOnce(): void
    {
        $this->transport->expect('GET', self::PATH, 200, self::page(self::items('a', 25), SpaceshipClient::MAX_ITEMS + 1));

        try {
            $this->client()->fetchAll();
            self::fail('Expected too_many_pages');
        } catch (RegistrarUnavailable $e) {
            self::assertSame('too_many_pages', $e->reason);
        }
        self::assertCount(1, $this->transport->sent);
    }

    public function testA429WaitsAndRetriesThenGivesUp(): void
    {
        $this->transport
            ->expect('GET', self::PATH, 429)
            ->expect('GET', self::PATH, 200, self::page(self::items('a', 1), 1));
        self::assertCount(1, $this->client()->fetchAll()->items);
        self::assertSame([2000], $this->pauses);

        $this->pauses = [];
        for ($i = 0; $i < 4; $i++) {
            $this->transport->expect('GET', self::PATH, 429);
        }
        try {
            $this->client()->fetchAll();
            self::fail('Expected rate_limited');
        } catch (RegistrarUnavailable $e) {
            self::assertSame('rate_limited', $e->reason);
        }
        self::assertSame([2000, 4000, 8000], $this->pauses);
        $this->transport->assertScriptConsumed();
    }

    /** @return iterable<string, array{int, array<string, mixed>|null, string}> */
    public static function failures(): iterable
    {
        yield 'http 401' => [401, ['detail' => 'Invalid key ' . self::API_KEY], 'unauthorised'];
        yield 'http 403' => [403, null, 'unauthorised'];
        yield 'http 500' => [500, ['detail' => 'Invalid state'], 'provider_error'];
        yield 'no total' => [200, ['items' => []], 'malformed'];
        yield 'items not a list' => [200, ['items' => ['a' => 1], 'total' => 1], 'malformed'];
        yield 'price in EUR' => [200, self::page([SpaceshipTldParserTest::item('com', ['renew' => [SpaceshipTldParserTest::price('9', '9', 1, 'y', 'EUR')]])], 1), 'malformed'];
    }

    /** @param array<string, mixed>|null $body */
    #[DataProvider('failures')]
    public function testFailuresBecomeFixedReasonsWithoutProviderText(int $status, ?array $body, string $reason): void
    {
        $this->transport->expect('GET', self::PATH, $status, $body);

        try {
            $this->client()->fetchAll();
            self::fail('Expected ' . $reason);
        } catch (RegistrarUnavailable $e) {
            self::assertSame($reason, $e->reason);
            self::assertStringNotContainsString(self::API_KEY, $e->getMessage());
            self::assertStringNotContainsString('Invalid', $e->getMessage());
        }
    }

    public function testAMissingCredentialIsRefusedBeforeAnyCall(): void
    {
        try {
            $this->client('')->fetchAll();
            self::fail('Expected credential_missing');
        } catch (RegistrarUnavailable $e) {
            self::assertSame('credential_missing', $e->reason);
        }
        self::assertSame([], $this->transport->sent);
    }

    public function testThePriceListIsAReadAndNeverGoesThroughCall(): void
    {
        self::assertSame(['GET', '/tlds/pricing'], array_slice(SpaceshipOperation::TldPricing->spec(), 0, 2));
        self::assertFalse(SpaceshipOperation::TldPricing->spec()[2]->isWrite());

        $this->expectException(\LogicException::class);
        $this->client()->call(SpaceshipOperation::TldPricing);
    }
}
