<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Provider\Http;

use PaxofiCloud\Application\Monitoring\CallOutcome;
use PaxofiCloud\Application\Monitoring\MonitoredService;
use PaxofiCloud\Integration\Provider\Http\MonitoredTransport;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderRequest;
use PaxofiCloud\Integration\Provider\Http\TransportFailure;
use PaxofiCloud\Integration\Provider\ProviderCredential;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryServiceCallLog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Recording real calls (THREAT-MODEL-SERVICE-STATUS.md SS-2, SS-3; SS-T1, SS-T2). */
final class MonitoredTransportTest extends TestCase
{
    private const string BASE = 'https://api.example-pay.com';

    private FakeProviderTransport $inner;
    private InMemoryServiceCallLog $log;

    protected function setUp(): void
    {
        $this->inner = new FakeProviderTransport();
        $this->log = new InMemoryServiceCallLog();
    }

    private function transport(): MonitoredTransport
    {
        return new MonitoredTransport($this->inner, $this->log, new FixedClock(new \DateTimeImmutable('2026-12-12T10:00:00Z')), [
            [new ProviderEndpoint(self::BASE), MonitoredService::Paystack],
        ]);
    }

    private function credential(): ProviderCredential
    {
        return new ProviderCredential('paystack-live', 'sk_live_secret_value');
    }

    /** @return iterable<string, array{int, CallOutcome}> */
    public static function statuses(): iterable
    {
        yield '200' => [200, CallOutcome::Ok];
        yield '302' => [302, CallOutcome::Ok];
        yield '404 is an answer' => [404, CallOutcome::Answered];
        yield '422 is an answer' => [422, CallOutcome::Answered];
        yield '401' => [401, CallOutcome::AuthRefused];
        yield '403' => [403, CallOutcome::AuthRefused];
        yield '429' => [429, CallOutcome::RateLimited];
        yield '500' => [500, CallOutcome::ServerError];
        yield '503' => [503, CallOutcome::ServerError];
    }

    #[DataProvider('statuses')]
    public function testEachCallIsRecordedByOutcomeClassAndCodeAndTheResponseIsUnchanged(int $status, CallOutcome $outcome): void
    {
        $this->inner->expect('GET', '/transaction/verify/REF-123', $status, ['data' => 'customer@example.com']);

        $response = $this->transport()->send(self::BASE, ProviderRequest::get('/transaction/verify/REF-123'), $this->credential());

        self::assertSame($status, $response->status);
        self::assertStringContainsString('customer@example.com', $response->body);
        self::assertCount(1, $this->log->records);
        $record = $this->log->records[0];
        self::assertSame(MonitoredService::Paystack, $record['service']);
        self::assertSame($outcome, $record['outcome']);
        self::assertSame($status, $record['code']);
        self::assertGreaterThanOrEqual(0, $record['ms']);
        // SS-T1: only the service, class, code and time are recorded; nothing from the request or reply.
        self::assertSame(['service', 'outcome', 'code', 'ms'], array_keys($record));
    }

    public function testANetworkFailureIsRecordedAndTheSameExceptionIsRethrown(): void
    {
        $this->inner->expectFailure('GET', '/bank');

        try {
            $this->transport()->send(self::BASE, ProviderRequest::get('/bank'), $this->credential());
            self::fail('Expected the transport failure.');
        } catch (TransportFailure) {
        }

        self::assertSame(CallOutcome::NoResponse, $this->log->records[0]['outcome']);
        self::assertSame(0, $this->log->records[0]['code']);
    }

    public function testAFailureToRecordNeverChangesTheCall(): void
    {
        $this->log->fail = true;
        $this->inner->expect('GET', '/bank', 200, ['ok' => true]);

        $response = $this->transport()->send(self::BASE, ProviderRequest::get('/bank'), $this->credential());

        self::assertSame(200, $response->status);
    }

    public function testACallToAnotherBaseUrlPassesThroughUnrecorded(): void
    {
        $this->inner->expect('GET', '/bank', 200, ['ok' => true]);

        $this->transport()->send('https://other.example.com', ProviderRequest::get('/bank'), $this->credential());

        self::assertSame([], $this->log->records);
        self::assertCount(1, $this->inner->sent);
    }
}
