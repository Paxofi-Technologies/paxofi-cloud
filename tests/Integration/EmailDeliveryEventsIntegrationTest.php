<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Email\Delivery\DeliveryEvent;
use PaxofiCloud\Application\Email\Delivery\DeliveryOutcome;
use PaxofiCloud\Application\Email\Delivery\DeliveryReason;
use PaxofiCloud\Application\Email\Delivery\EmailDeliveryFilter;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Email\MysqlEmailDeliveryEvents;
use PaxofiCloud\Infrastructure\Email\MysqlEmailOutbox;
use PaxofiCloud\Infrastructure\Email\OutboxSealer;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Tests\Support\MutableClock;

/** Email threat model E-15, M-19 to M-23 on real MySQL 8.4. */
final class EmailDeliveryEventsIntegrationTest extends IntegrationTestCase
{
    private MutableClock $clock;
    private MysqlEmailOutbox $outbox;
    private MysqlEmailDeliveryEvents $events;
    private Repository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $app = AppFactory::create(self::basePath());
        $connection = Resolve::get($app->container(), Connection::class);
        $this->repository = Resolve::get($app->container(), Repository::class);
        (new Migrator($connection, $this->repository, new MysqlAdvisoryLock($this->repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));

        $pair = OutboxSealer::generateKeyPair();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-11 09:00:00 UTC'));
        $this->outbox = new MysqlEmailOutbox($connection, $this->repository, OutboxSealer::forOpening($pair['public'], $pair['secret']), $this->clock);
        $this->events = new MysqlEmailDeliveryEvents($connection, $this->repository);
    }

    public function testAReportIsStoredAgainstItsRowAndShownWithoutTheAddress(): void
    {
        $id = $this->sent('ada@example.ng', 'brevo', '<m-1@smtp-relay.mailin.fr>');

        self::assertTrue($this->events->record($this->event('brevo', DeliveryOutcome::HardBounce, 'ada@example.ng', messageId: '<m-1@smtp-relay.mailin.fr>', reason: DeliveryReason::InvalidAddress), $this->clock->now()));

        $row = $this->events->page(EmailDeliveryFilter::from([]), 10)[0];
        self::assertSame([$id, 'sent', 'brevo', 'hard_bounce', 'invalid_address', 1], [$row['id'], $row['status'], $row['provider'], $row['outcome'], $row['reason'], $row['reports']]);
        $stored = $this->repository->fetchAll('SELECT * FROM email_delivery_events');
        self::assertCount(1, $stored);
        self::assertStringNotContainsString('ada@example.ng', json_encode($stored, JSON_THROW_ON_ERROR), 'M-21');
    }

    public function testBrevoReportsMatchMailSentThroughBrevosRelayByOutboxId(): void
    {
        $id = $this->sent('ada@example.ng', 'brevo-smtp', '<' . str_repeat('c', 32) . '@paxofi.com>');

        self::assertTrue($this->events->record($this->event('brevo', DeliveryOutcome::Delivered, 'ada@example.ng', outboxId: $id), $this->clock->now()));
    }

    public function testAReportForAnotherRecipientOrProviderIsDropped(): void
    {
        $id = $this->sent('ada@example.ng', 'postmark', 'pm-1');

        self::assertFalse($this->events->record($this->event('postmark', DeliveryOutcome::Delivered, 'eve@example.ng', messageId: 'pm-1'), $this->clock->now()), 'M-19: wrong recipient');
        self::assertFalse($this->events->record($this->event('brevo', DeliveryOutcome::Delivered, 'ada@example.ng', outboxId: $id), $this->clock->now()), 'M-19: wrong provider');
        self::assertFalse($this->events->record($this->event('postmark', DeliveryOutcome::Delivered, 'ada@example.ng', messageId: 'pm-unknown'), $this->clock->now()));
        self::assertSame([], $this->repository->fetchAll('SELECT id FROM email_delivery_events'));
    }

    public function testTheSameReportIsStoredOnceAndARowKeepsAtMostTwenty(): void
    {
        $this->sent('ada@example.ng', 'resend', 're-1');
        $event = $this->event('resend', DeliveryOutcome::Deferred, 'ada@example.ng', messageId: 're-1', key: 'same');

        self::assertTrue($this->events->record($event, $this->clock->now()));
        self::assertFalse($this->events->record($event, $this->clock->now()), 'M-20: replay');
        for ($i = 0; $i < 25; ++$i) {
            $this->events->record($this->event('resend', DeliveryOutcome::Deferred, 'ada@example.ng', messageId: 're-1', key: 'k' . $i), $this->clock->now());
        }
        self::assertSame(MysqlEmailDeliveryEvents::MAX_EVENTS_PER_MESSAGE, count($this->repository->fetchAll('SELECT id FROM email_delivery_events')), 'M-22');
    }

    public function testFiltersByAddressHashOutcomeAndPage(): void
    {
        $ada = $this->sent('ada@example.ng', 'postmark', 'pm-a');
        $this->clock->advance('+1 second');
        $this->sent('bola@example.ng', 'postmark', 'pm-b');
        $this->events->record($this->event('postmark', DeliveryOutcome::Delivered, 'ada@example.ng', messageId: 'pm-a'), $this->clock->now());

        self::assertSame([$ada], array_column($this->events->page(EmailDeliveryFilter::from(['email' => 'ADA@example.ng']), 10), 'id'));
        self::assertSame([$ada], array_column($this->events->page(EmailDeliveryFilter::from(['outcome' => 'delivered']), 10), 'id'));
        self::assertCount(1, $this->events->page(EmailDeliveryFilter::from(['outcome' => 'none']), 10));
        $first = $this->events->page(EmailDeliveryFilter::from([]), 1)[0]['id'];
        self::assertSame([$ada], array_column($this->events->page(EmailDeliveryFilter::from(['before' => $first]), 10), 'id'), 'newest first, then older');
        self::assertSame('delivered', $this->events->events($ada)[0]['outcome']);
    }

    private function sent(string $to, string $provider, string $messageId): string
    {
        $id = $this->outbox->enqueue(new EmailAddress($to), 'verify-email', ['token' => 'abcdefghijklmnopqrstuvwxyz012345ABCDEFGH']);
        $this->outbox->markSent($id, $provider, $messageId, $this->clock->now());

        return $id;
    }

    private function event(string $provider, DeliveryOutcome $outcome, string $to, ?string $messageId = null, ?string $outboxId = null, ?DeliveryReason $reason = null, string $key = 'k'): DeliveryEvent
    {
        return new DeliveryEvent($provider, hash('sha256', $provider . $key . $outcome->value), $outcome, $reason, $this->clock->now(), $messageId, $outboxId, [DeliveryEvent::hashRecipient($to)]);
    }
}
