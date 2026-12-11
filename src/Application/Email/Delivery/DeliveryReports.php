<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Email\Delivery;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DeliveryReportSource;
use PaxofiCloud\Application\Contracts\EmailDeliveryEventStore;
use PaxofiCloud\Application\Contracts\RateLimiter;

/**
 * Receives the providers' delivery-report webhooks (email threat model E-15).
 * Reports are display-only: they are stored against the outbox row they
 * describe and never change it, send anything or suppress an address, so a
 * forged or replayed report can at most mislabel one row (M-19, M-20).
 *
 * Answers: 200 stored, duplicate or not ours (providers stop retrying); 401
 * bad or missing credentials; 400 unreadable; 404 provider not configured;
 * 429 over the per-provider rate. Rejections are audited at most once a
 * minute per provider and reason (M-22).
 */
final readonly class DeliveryReports
{
    public const array PROVIDERS = ['brevo', 'postmark', 'resend'];
    public const int MAX_AGE_SECONDS = 7 * 86400;
    public const int MAX_FUTURE_SECONDS = 300;
    public const int REQUESTS_PER_MINUTE = 600;
    public const int MAX_EVENTS_PER_REQUEST = 100;

    /** @param array<string, DeliveryReportSource> $sources configured providers only */
    public function __construct(
        private array $sources,
        private EmailDeliveryEventStore $store,
        private RateLimiter $limiter,
        private AuditTrail $audit,
        private Clock $clock,
        private Logger $logger,
    ) {
        foreach ($sources as $name => $source) {
            if (!in_array($name, self::PROVIDERS, true) || $source->provider() !== $name) {
                throw new \InvalidArgumentException('Delivery report sources must be keyed by their provider name.');
            }
        }
    }

    /** @param array<string, string> $headers lower-case names */
    public function receive(string $provider, string $rawBody, array $headers, ClientContext $client): int
    {
        $source = $this->sources[$provider] ?? null;
        if ($source === null) {
            // Unconfigured receivers look like any unknown path (E-15).
            return 404;
        }
        if ($this->limiter->hit('email:delivery_webhook:' . $provider, self::REQUESTS_PER_MINUTE, 60) > 0) {
            return 429;
        }
        $now = $this->clock->now();
        try {
            $source->authenticate($rawBody, $headers, $now);
            $events = $source->events($rawBody, $headers);
        } catch (DeliveryWebhookRejected $e) {
            $this->rejected($provider, $e->reason, $client);

            return $e->isAuthentication() ? 401 : 400;
        }

        $stored = 0;
        foreach (array_slice($events, 0, self::MAX_EVENTS_PER_REQUEST) as $event) {
            $age = $now->getTimestamp() - $event->occurredAt->getTimestamp();
            if ($age > self::MAX_AGE_SECONDS || $age < -self::MAX_FUTURE_SECONDS) {
                continue;
            }
            if ($this->store->record($event, $now)) {
                ++$stored;
            }
        }
        $this->logger->info('email.delivery_reports_received', ['provider' => $provider, 'events' => count($events), 'stored' => $stored]);

        return 200;
    }

    private function rejected(string $provider, string $reason, ClientContext $client): void
    {
        $this->logger->warning('email.delivery_webhook_rejected', ['provider' => $provider, 'reason' => $reason]);
        if ($this->limiter->hit('email:delivery_webhook_rejected:' . $provider . ':' . $reason, 1, 60) > 0) {
            return;
        }
        $this->audit->record(AuditEventType::EMAIL_WEBHOOK_REJECTED, AuditEvent::FAILURE, $client, details: [
            'provider' => $provider,
            'reason' => $reason,
        ]);
    }
}
