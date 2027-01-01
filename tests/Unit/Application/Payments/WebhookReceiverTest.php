<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Payments;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Payments\RefundHint;
use PaxofiCloud\Application\Payments\TransferHint;
use PaxofiCloud\Application\Payments\WebhookHint;
use PaxofiCloud\Application\Payments\WebhookReceiver;
use PaxofiCloud\Application\Payments\WebhookRejected;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Http\Controllers\WebhookController;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryGatewayEventStore;
use PaxofiCloud\Tests\Support\InMemoryWebhookStatusStore;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\ScriptedGatewayWebhooks;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use Paxofi\Core\Http\Request;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PAYMENTS.md PY-7, PY-8; PT-01, PT-15, PT-18, PT-19; PAY-005. */
final class WebhookReceiverTest extends TestCase
{
    private const string BODY = '{"event":"charge.success","data":{"reference":"x","customer":{"email":"payer@example.invalid"}}}';

    private ScriptedGatewayWebhooks $webhooks;
    private InMemoryGatewayEventStore $events;
    private ScriptedRateLimiter $limiter;
    private InMemoryAuditLog $audit;
    private RecordingLogger $logger;
    private InMemoryWebhookStatusStore $status;
    private PaymentReference $reference;

    protected function setUp(): void
    {
        $this->webhooks = new ScriptedGatewayWebhooks();
        $this->events = new InMemoryGatewayEventStore();
        $this->limiter = new ScriptedRateLimiter();
        $this->audit = new InMemoryAuditLog();
        $this->logger = new RecordingLogger();
        $this->status = new InMemoryWebhookStatusStore();
        $this->reference = PaymentReference::generate(new \DateTimeImmutable('2026-10-31T10:00:00Z'));
    }

    private function receiver(): WebhookReceiver
    {
        return new WebhookReceiver($this->webhooks, $this->events, $this->limiter, AuditFixtures::trail($this->audit), new FixedClock(new \DateTimeImmutable('2026-10-31T10:02:00Z')), $this->logger, $this->status);
    }

    private function receive(Gateway $gateway = Gateway::Paystack, string $body = self::BODY): int
    {
        return $this->receiver()->receive($gateway, $body, ['x-paystack-signature' => 'abc'], ClientContext::ip('192.0.2.7'));
    }

    private function genuine(Gateway $gateway = Gateway::Paystack): void
    {
        $this->webhooks->webhookAnswer = fn (): WebhookHint => new WebhookHint($gateway, $this->reference, $gateway === Gateway::Paystack ? 'charge.success' : 'charge.completed');
    }

    public function testAGenuineEventIsRecordedAndBringsTheCheckForward(): void
    {
        $this->genuine();

        self::assertSame(200, $this->receive());

        self::assertCount(1, $this->events->events);
        self::assertSame([$this->reference->value], $this->events->broughtForward);
        $event = array_values($this->events->events)[0];
        self::assertSame(hash('sha256', self::BODY), $event['payload'], 'PT-15: only the payload hash is kept');
        self::assertSame([['genuine', 'paystack', 'charge.success']], $this->status->writes, 'ER-9');
    }

    public function testARefundEventOnlyBringsTheRefundCheckForward(): void
    {
        $this->webhooks->webhookAnswer = fn (): RefundHint => new RefundHint(Gateway::Paystack, 'refund.processed', $this->reference, null);

        self::assertSame(200, $this->receive());
        self::assertSame(200, $this->receive(), 'a replay changes nothing');

        self::assertCount(1, $this->events->refundEvents, 'PT-50: recorded once, and only as a reason to fetch');
        self::assertSame([], $this->events->broughtForward, 'no payment check is touched');
    }

    public function testATransferEventOnlyMakesItsCheckDue(): void
    {
        $this->webhooks->webhookAnswer = static fn (): TransferHint => new TransferHint(Gateway::Paystack, 'T123456789abc', 'charge.success');

        self::assertSame(200, $this->receive());
        self::assertSame(200, $this->receive(), 'a replay changes nothing');

        self::assertSame(['T123456789abc'], $this->events->transfers, 'BT-5: recorded once, only as a reason to ask Paystack');
        self::assertSame([], $this->events->broughtForward, 'no payment check is touched');
    }

    public function testARetryOrReplayIsAcceptedButChangesNothing(): void
    {
        $this->genuine();
        $this->receive();

        self::assertSame(200, $this->receive(), 'gateways stop retrying on 200');
        self::assertCount(1, $this->events->events);
        self::assertCount(1, $this->events->broughtForward, 'PT-19');
    }

    public function testABadSignatureIs401AndNothingIsStored(): void
    {
        $this->webhooks->webhookAnswer = static fn (): \Throwable => new WebhookRejected('signature_invalid');

        self::assertSame(401, $this->receive());

        self::assertSame([], $this->events->events, 'PT-01');
        self::assertSame([AuditEventType::PAYMENT_WEBHOOK_REJECTED], $this->audit->types());
        self::assertSame(['gateway' => 'paystack', 'reason' => 'signature_invalid'], $this->audit->events[0]->details);
    }

    public function testAMissingSignatureIs401AndAnUnreadableBody400(): void
    {
        $this->webhooks->webhookAnswer = static fn (): \Throwable => new WebhookRejected('signature_missing');
        self::assertSame(401, $this->receive());

        $this->webhooks->webhookAnswer = static fn (): \Throwable => new WebhookRejected('malformed');
        self::assertSame(400, $this->receive());
    }

    public function testAFloodOfForgeriesIsAuditedOnceAMinute(): void
    {
        $this->webhooks->webhookAnswer = static fn (): \Throwable => new WebhookRejected('signature_invalid');

        for ($i = 0; $i < 50; $i++) {
            self::assertSame(401, $this->receive());
        }

        self::assertCount(1, $this->audit->events);
        self::assertSame([['rejected', 'paystack', 'signature_invalid']], $this->status->writes, 'PT-72: written only when audited');
    }

    public function testTheWebhookAnswerNeverDependsOnTheStatusTable(): void
    {
        $this->status->fail = true;
        $this->genuine();
        self::assertSame(200, $this->receive());
        self::assertCount(1, $this->events->events);

        $this->webhooks->webhookAnswer = static fn (): \Throwable => new WebhookRejected('signature_invalid');
        self::assertSame(401, $this->receive());
    }

    public function testAnEventWeDoNotActOnIsAcknowledged(): void
    {
        $this->webhooks->webhookAnswer = static fn (): ?WebhookHint => null;

        self::assertSame(200, $this->receive());
        self::assertSame([], $this->events->events);
        self::assertSame([['genuine', 'paystack', null]], $this->status->writes, 'genuine, so the URL and key are right');
    }

    public function testAMissingGatewayKeyAsksTheGatewayToRetry(): void
    {
        $this->webhooks->webhookAnswer = static fn (): \Throwable => new GatewayUnavailable('credential_missing');

        self::assertSame(503, $this->receive());
        self::assertSame([], $this->events->events);
    }

    public function testAnEventForTheOtherGatewayIsRefused(): void
    {
        $this->genuine(Gateway::Flutterwave);

        self::assertSame(400, $this->receive(Gateway::Paystack));
        self::assertSame([], $this->events->events);
    }

    public function testTheBodyNeverReachesTheLogs(): void
    {
        $this->genuine();
        $this->receive();
        $this->webhooks->webhookAnswer = static fn (): \Throwable => new WebhookRejected('signature_invalid');
        $this->receive();

        self::assertStringNotContainsString('payer@example.invalid', json_encode($this->logger->records, JSON_THROW_ON_ERROR));
    }

    public function testTheControllerPassesTheRawBodyAndSingleValuedHeaders(): void
    {
        $seenBody = null;
        $seenHeaders = [];
        $this->webhooks->webhookAnswer = function (string $body, array $headers) use (&$seenBody, &$seenHeaders): WebhookHint {
            $seenBody = $body;
            $seenHeaders = $headers;

            return new WebhookHint(Gateway::Flutterwave, $this->reference, 'charge.completed');
        };
        $request = new Request('POST', '/webhooks/flutterwave', ['Verif-Hash' => ['h1'], 'X-Twice' => ['a', 'b']], self::BODY);

        $response = (new WebhookController($this->receiver()))->flutterwave($request);

        self::assertSame(200, $response->status());
        self::assertSame(self::BODY, $seenBody);
        self::assertSame('h1', $seenHeaders['verif-hash'] ?? null);
        self::assertArrayNotHasKey('x-twice', $seenHeaders, 'a repeated header is not trusted');
    }
}
