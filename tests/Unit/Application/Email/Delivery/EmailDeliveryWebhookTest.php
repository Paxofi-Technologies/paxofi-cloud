<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Email\Delivery;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\EmailDeliveryEventStore;
use PaxofiCloud\Application\Email\Delivery\DeliveryEvent;
use PaxofiCloud\Application\Email\Delivery\DeliveryOutcome;
use PaxofiCloud\Application\Email\Delivery\DeliveryReason;
use PaxofiCloud\Application\Email\Delivery\DeliveryReports;
use PaxofiCloud\Infrastructure\Email\DeliveryReportSources;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** Delivery-report webhooks (email threat model E-15, M-19, M-20, M-21, M-22). */
final class EmailDeliveryWebhookTest extends TestCase
{
    private const string BREVO_TOKEN = 'brevo-token-0123456789abcdef0123456789';
    private const string POSTMARK_SECRET = 'postmark-secret-0123456789abcdef01234';
    private const string RESEND_KEY = 'resend-signing-key-24byte';
    private const string OUTBOX = '0123456789abcdef0123456789abcdef';
    private const string NOW = '2026-12-11T10:00:00Z';

    private InMemoryAuditLog $audit;
    private ScriptedRateLimiter $limiter;
    private RecordingLogger $logger;
    /** @var list<DeliveryEvent> */
    private array $stored = [];

    protected function setUp(): void
    {
        $this->audit = new InMemoryAuditLog();
        $this->limiter = new ScriptedRateLimiter();
        $this->logger = new RecordingLogger();
    }

    public function testBrevoEventWithTheBearerTokenIsStoredAndReducedToFixedValues(): void
    {
        $body = self::brevo(['event' => 'invalid_email', 'reason' => 'mailbox ada@example.ng does not exist']);

        self::assertSame(200, $this->receive('brevo', $body, ['authorization' => 'Bearer ' . self::BREVO_TOKEN]));

        self::assertCount(1, $this->stored);
        $event = $this->stored[0];
        self::assertSame(['brevo', DeliveryOutcome::HardBounce, DeliveryReason::InvalidAddress], [$event->provider, $event->outcome, $event->reason]);
        self::assertSame(self::OUTBOX, $event->outboxId);
        self::assertSame('<202612110959.1@smtp-relay.mailin.fr>', $event->providerMessageId);
        self::assertSame([hash('sha256', 'ada@example.ng')], $event->recipientHashes);
        self::assertStringNotContainsString('ada@example.ng', serialize($event), 'M-21: no address or provider text is kept');
    }

    public function testBrevoWithoutOrWithAWrongTokenIsRefusedAndAuditedOnce(): void
    {
        self::assertSame(401, $this->receive('brevo', self::brevo([]), []));
        self::assertSame(401, $this->receive('brevo', self::brevo([]), ['authorization' => 'Bearer wrong']));
        self::assertSame(401, $this->receive('brevo', self::brevo(['event' => 'deferred']), ['authorization' => 'Bearer also-wrong']));

        self::assertSame([], $this->stored);
        self::assertSame([AuditEventType::EMAIL_WEBHOOK_REJECTED, AuditEventType::EMAIL_WEBHOOK_REJECTED], $this->audit->types(), 'once per reason per minute (M-22)');
    }

    public function testBrevoOpensAndClicksAreIgnoredAndBatchesAreRead(): void
    {
        $body = json_encode([
            json_decode(self::brevo(['event' => 'opened']), true),
            json_decode(self::brevo(['event' => 'delivered']), true),
            json_decode(self::brevo(['event' => 'spam']), true),
        ], JSON_THROW_ON_ERROR);

        self::assertSame(200, $this->receive('brevo', $body, ['authorization' => 'Bearer ' . self::BREVO_TOKEN]));

        self::assertSame([DeliveryOutcome::Delivered, DeliveryOutcome::Complaint], array_map(static fn (DeliveryEvent $e) => $e->outcome, $this->stored));
    }

    public function testBrevoRelayMailIsMatchedByOurOwnMessageId(): void
    {
        $body = json_encode(['event' => 'delivered', 'email' => 'ada@example.ng', 'message-id' => '<' . self::OUTBOX . '@paxofi.com>', 'ts_event' => strtotime(self::NOW) - 5], JSON_THROW_ON_ERROR);

        self::assertSame(200, $this->receive('brevo', $body, ['authorization' => 'Bearer ' . self::BREVO_TOKEN]));
        self::assertSame(self::OUTBOX, $this->stored[0]->outboxId);
    }

    public function testPostmarkBounceWithBasicCredentialsIsStored(): void
    {
        $body = json_encode([
            'RecordType' => 'Bounce', 'ID' => 4323372036854775807, 'Type' => 'HardBounce', 'TypeCode' => 1,
            'MessageID' => '883953f4-6105-42a2-a16a-77a8eac79483', 'Email' => 'Ada@Example.ng',
            'BouncedAt' => '2026-12-11T09:58:54.9070259Z', 'Description' => 'secret text', 'Metadata' => ['outbox_id' => self::OUTBOX],
        ], JSON_THROW_ON_ERROR);

        self::assertSame(200, $this->receive('postmark', $body, ['authorization' => 'Basic ' . base64_encode('paxoficloud:' . self::POSTMARK_SECRET)]));

        $event = $this->stored[0];
        self::assertSame([DeliveryOutcome::HardBounce, self::OUTBOX], [$event->outcome, $event->outboxId]);
        self::assertSame([hash('sha256', 'ada@example.ng')], $event->recipientHashes, 'the address is compared case-insensitively');
        self::assertSame('2026-12-11 09:58:54', $event->occurredAt->format('Y-m-d H:i:s'));
    }

    public function testPostmarkWithAWrongPasswordIsRefused(): void
    {
        $body = json_encode(['RecordType' => 'Delivery', 'MessageID' => 'm-1', 'Recipient' => 'ada@example.ng', 'DeliveredAt' => '2026-12-11T09:58:54Z'], JSON_THROW_ON_ERROR);

        self::assertSame(401, $this->receive('postmark', $body, ['authorization' => 'Basic ' . base64_encode('paxoficloud:guess')]));
        self::assertSame(401, $this->receive('postmark', $body, ['authorization' => 'Bearer ' . self::POSTMARK_SECRET]));
        self::assertSame([], $this->stored);
    }

    public function testResendSignedEventIsStored(): void
    {
        $body = self::resendBody('email.bounced', ['bounce' => ['type' => 'Transient', 'subType' => 'General', 'message' => 'ada@example.ng full']]);

        self::assertSame(200, $this->receive('resend', $body, self::svix('msg_1', $body, strtotime(self::NOW))));

        $event = $this->stored[0];
        self::assertSame([DeliveryOutcome::SoftBounce, 're-9', null], [$event->outcome, $event->providerMessageId, $event->outboxId]);
    }

    public function testResendWithABadSignatureOrAStaleTimestampIsRefused(): void
    {
        $body = self::resendBody('email.delivered', []);
        $headers = self::svix('msg_2', $body, strtotime(self::NOW));

        self::assertSame(401, $this->receive('resend', $body . ' ', $headers), 'any change to the body breaks the signature');
        self::assertSame(401, $this->receive('resend', $body, self::svix('msg_2', $body, strtotime(self::NOW) - 301)), 'M-20: outside five minutes');
        self::assertSame(401, $this->receive('resend', $body, ['svix-id' => 'msg_2', 'svix-timestamp' => (string) strtotime(self::NOW)]));
        self::assertSame([], $this->stored);
    }

    public function testEventsOlderThanSevenDaysAreDropped(): void
    {
        $body = self::brevo(['ts_event' => strtotime(self::NOW) - DeliveryReports::MAX_AGE_SECONDS - 1]);

        self::assertSame(200, $this->receive('brevo', $body, ['authorization' => 'Bearer ' . self::BREVO_TOKEN]));
        self::assertSame([], $this->stored);
    }

    public function testAnUnconfiguredProviderAnswers404(): void
    {
        $reports = $this->reports([]);

        self::assertSame(404, $reports->receive('resend', '{}', [], ClientContext::ip('192.0.2.7')));
        self::assertSame([], $this->audit->types());
    }

    public function testMalformedBodiesAre400(): void
    {
        self::assertSame(400, $this->receive('brevo', '{not json', ['authorization' => 'Bearer ' . self::BREVO_TOKEN]));
    }

    public function testTheRateLimitAnswers429BeforeAnyCheck(): void
    {
        $this->limiter->hits['email:delivery_webhook:brevo'] = DeliveryReports::REQUESTS_PER_MINUTE;

        self::assertSame(429, $this->receive('brevo', self::brevo([]), ['authorization' => 'Bearer ' . self::BREVO_TOKEN]));
        self::assertSame([], $this->stored);
    }

    public function testWeakSharedSecretsAreRefusedAtStartUp(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DeliveryReportSources::fromEnvironment(static fn (string $name): string|false => $name === 'EMAIL_WEBHOOK_BREVO_TOKEN' ? 'short' : false);
    }

    /** @param array<string, string> $headers */
    private function receive(string $provider, string $body, array $headers): int
    {
        return $this->reports(DeliveryReportSources::fromEnvironment(static fn (string $name): string|false => match ($name) {
            'EMAIL_WEBHOOK_BREVO_TOKEN' => self::BREVO_TOKEN,
            'EMAIL_WEBHOOK_POSTMARK_SECRET' => self::POSTMARK_SECRET,
            'EMAIL_WEBHOOK_RESEND_SECRET' => 'whsec_' . base64_encode(self::RESEND_KEY),
            default => false,
        }))->receive($provider, $body, $headers, ClientContext::ip('192.0.2.7'));
    }

    /** @param array<string, \PaxofiCloud\Application\Contracts\DeliveryReportSource> $sources */
    private function reports(array $sources): DeliveryReports
    {
        $store = new class ($this) implements EmailDeliveryEventStore {
            public function __construct(private EmailDeliveryWebhookTest $test)
            {
            }

            public function record(DeliveryEvent $event, \DateTimeImmutable $now): bool
            {
                $this->test->stored($event);

                return true;
            }
        };

        return new DeliveryReports($sources, $store, $this->limiter, AuditFixtures::trail($this->audit), new FixedClock(new \DateTimeImmutable(self::NOW)), $this->logger);
    }

    public function stored(DeliveryEvent $event): void
    {
        $this->stored[] = $event;
    }

    /** @param array<string, mixed> $overrides */
    private static function brevo(array $overrides): string
    {
        return json_encode($overrides + [
            'event' => 'delivered', 'email' => 'ada@example.ng', 'id' => 123, 'message-id' => '<202612110959.1@smtp-relay.mailin.fr>',
            'ts_event' => strtotime(self::NOW) - 60, 'X-Mailin-custom' => 'outbox:' . self::OUTBOX, 'tags' => ['verify-email'],
        ], JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $extra */
    private static function resendBody(string $type, array $extra): string
    {
        return json_encode(['type' => $type, 'created_at' => '2026-12-11T09:59:00.000Z', 'data' => $extra + [
            'email_id' => 're-9', 'to' => ['ada@example.ng'], 'subject' => 'Confirm',
        ]], JSON_THROW_ON_ERROR);
    }

    /** @return array<string, string> */
    private static function svix(string $id, string $body, int|false $timestamp): array
    {
        $timestamp = (string) (int) $timestamp;
        $signature = base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $body, self::RESEND_KEY, true));

        return ['svix-id' => $id, 'svix-timestamp' => $timestamp, 'svix-signature' => 'v1,bm90IGl0 v1,' . $signature];
    }
}
