<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Email;

use PaxofiCloud\Application\Email\QuotaReading;
use PaxofiCloud\Integration\Email\BrevoAccountQuota;
use PaxofiCloud\Integration\Provider\ProviderCredential;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Email threat model E-18; M-35 to M-38. */
final class BrevoAccountQuotaTest extends TestCase
{
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
    }

    public function testReadsOnlyTheEmailSendCreditsAndNothingPersonal(): void
    {
        $transport = (new FakeProviderTransport())->expect('GET', '/account', 200, [
            'email' => 'owner@example.ng',
            'firstName' => 'Ada',
            'lastName' => 'Owner',
            'companyName' => 'Owner Ltd',
            'address' => ['street' => '1 Secret Road', 'city' => 'Lagos', 'zipCode' => '100001', 'country' => 'Nigeria'],
            'plan' => [
                ['type' => 'subscription', 'creditsType' => 'sendLimit', 'credits' => 1500.75, 'startDate' => '1700000000', 'endDate' => null],
                ['type' => 'payAsYouGo', 'creditsType' => 'sendLimit', 'credits' => 250],
                ['type' => 'sms', 'creditsType' => 'sendLimit', 'credits' => 90_000],
            ],
            'relay' => ['enabled' => true, 'data' => ['userName' => 'owner@example.ng', 'relay' => 'smtp-relay.brevo.com', 'port' => 587]],
        ]);

        $reading = $this->quota($transport)->remaining();

        self::assertEquals(new QuotaReading(1750, false), $reading, 'sms credits are not email credits; fractions round down');
        $transport->assertScriptConsumed();
        self::assertSame('brevo-api', $transport->sent[0]['credentialId']);
        self::assertSame('https://api.brevo.com/v3', $transport->sent[0]['baseUrl']);
        self::assertSame([], $this->logger->records);
    }

    public function testAFreePlanIsMarkedFree(): void
    {
        $transport = (new FakeProviderTransport())->expect('GET', '/account', 200, ['plan' => [['type' => 'free', 'creditsType' => 'sendLimit', 'credits' => 42]]]);

        self::assertEquals(new QuotaReading(42, true), $this->quota($transport)->remaining());
    }

    /** @return iterable<string, array{mixed}> */
    public static function unusablePlans(): iterable
    {
        yield 'missing' => [null];
        yield 'not a list' => [['type' => 'free']];
        yield 'empty' => [[]];
        yield 'sms only' => [[['type' => 'sms', 'creditsType' => 'sendLimit', 'credits' => 10]]];
        yield 'other credit type' => [[['type' => 'subscription', 'creditsType' => 'monthlyLimit', 'credits' => 10]]];
        yield 'credits as text' => [[['type' => 'free', 'creditsType' => 'sendLimit', 'credits' => '300']]];
        yield 'negative credits' => [[['type' => 'free', 'creditsType' => 'sendLimit', 'credits' => -1]]];
        yield 'missing type' => [[['creditsType' => 'sendLimit', 'credits' => 10]]];
        yield 'one bad item among good' => [[['type' => 'subscription', 'creditsType' => 'sendLimit', 'credits' => 10], ['type' => 'payAsYouGo', 'creditsType' => 'sendLimit', 'credits' => null]]];
        yield 'too many items' => [array_fill(0, 21, ['type' => 'free', 'creditsType' => 'sendLimit', 'credits' => 1])];
    }

    #[DataProvider('unusablePlans')]
    public function testUnusablePlansAreUnknown(mixed $plan): void
    {
        self::assertNull(BrevoAccountQuota::read($plan));
    }

    public function testHugeValuesAreCapped(): void
    {
        self::assertEquals(new QuotaReading(QuotaReading::MAX_CREDITS, false), BrevoAccountQuota::read([
            ['type' => 'subscription', 'creditsType' => 'sendLimit', 'credits' => 1e300],
            ['type' => 'payAsYouGo', 'creditsType' => 'sendLimit', 'credits' => 999_999_999],
        ]));
    }

    /** @return iterable<string, array{int, string}> */
    public static function failures(): iterable
    {
        yield 'unauthorised' => [401, 'unauthorised'];
        yield 'forbidden' => [403, 'unauthorised'];
        yield 'rate limited' => [429, 'rate_limited'];
        yield 'server error' => [503, 'http_error'];
    }

    #[DataProvider('failures')]
    public function testRefusalsAreLoggedWithACodeAndNoBody(int $status, string $reason): void
    {
        $transport = (new FakeProviderTransport())->expect('GET', '/account', $status, ['message' => 'owner@example.ng is not allowed']);

        self::assertNull($this->quota($transport)->remaining());
        self::assertSame([['level' => 'warning', 'message' => 'email.quota_check_failed', 'context' => ['source' => 'brevo', 'reason' => $reason, 'status' => $status]]], $this->logger->records);
    }

    public function testTimeoutsAndBadJsonAreUnknownNotThrown(): void
    {
        $transport = (new FakeProviderTransport())->expectFailure('GET', '/account')->expectRaw('GET', '/account', 200, '<html>owner@example.ng</html>');
        $quota = $this->quota($transport);

        self::assertNull($quota->remaining());
        self::assertNull($quota->remaining());
        self::assertSame(['unreachable', 'malformed'], array_map(static fn (array $r): mixed => $r['context']['reason'] ?? null, $this->logger->records));
    }

    public function testASuccessWithoutSendCreditsIsLogged(): void
    {
        $transport = (new FakeProviderTransport())->expect('GET', '/account', 200, ['email' => 'owner@example.ng', 'plan' => []]);

        self::assertNull($this->quota($transport)->remaining());
        self::assertSame('no_send_credits', $this->logger->records[0]['context']['reason'] ?? null);
        self::assertStringNotContainsString('owner@example.ng', json_encode($this->logger->records, JSON_THROW_ON_ERROR));
    }

    private function quota(FakeProviderTransport $transport): BrevoAccountQuota
    {
        return new BrevoAccountQuota($transport, new ProviderCredential('brevo-api', 'xkeysib-test'), $this->logger);
    }
}
