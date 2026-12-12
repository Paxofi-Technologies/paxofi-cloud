<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Email\DeliveryCounts;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Email\MysqlEmailDeliveryStats;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;

/** Email threat model E-17 on real MySQL 8.4: the counts behind the delivery alerts. */
final class EmailDeliveryStatsIntegrationTest extends IntegrationTestCase
{
    private const string NOW = '2026-12-12 10:00:00.000000';

    private MysqlEmailDeliveryStats $stats;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $app = AppFactory::create(self::basePath());
        $connection = Resolve::get($app->container(), Connection::class);
        $repository = Resolve::get($app->container(), Repository::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        $this->stats = new MysqlEmailDeliveryStats($repository);
    }

    public function testCountsSentMessagesAndDistinctBouncedOrComplainedMessagesPerSource(): void
    {
        // Brevo's API and relay are one source; a message with two hard-bounce reports counts once.
        $bounced = self::sent('brevo', hoursAgo: 2, outcomes: ['hard_bounce', 'hard_bounce']);
        self::sent('brevo-smtp', hoursAgo: 3, outcomes: ['complaint']);
        self::sent('brevo', hoursAgo: 5, outcomes: ['delivered', 'soft_bounce']);
        self::sent('postmark', hoursAgo: 1, outcomes: ['hard_bounce']);
        // Outside the window: neither the old message nor its old report counts.
        self::sent('brevo', hoursAgo: 30, outcomes: ['hard_bounce']);
        // Our own SMTP server sends no reports and is not a source.
        self::sent('smtp', hoursAgo: 1, outcomes: []);
        self::pending();

        $counts = $this->stats->since((new \DateTimeImmutable(self::NOW . ' UTC'))->modify('-24 hours'));

        self::assertEquals([
            'brevo' => new DeliveryCounts(3, 1, 1),
            'postmark' => new DeliveryCounts(1, 1, 0),
        ], self::sorted($counts));
        self::assertNotSame('', $bounced);
    }

    public function testNothingSentMeansNoSources(): void
    {
        self::pending();

        self::assertSame([], $this->stats->since(new \DateTimeImmutable('2026-12-11 10:00:00 UTC')));
    }

    /**
     * @param array<string, DeliveryCounts> $counts
     * @return array<string, DeliveryCounts>
     */
    private static function sorted(array $counts): array
    {
        ksort($counts);

        return $counts;
    }

    /** @param list<string> $outcomes */
    private static function sent(string $provider, int $hoursAgo, array $outcomes): string
    {
        $id = bin2hex(random_bytes(16));
        $at = (new \DateTimeImmutable(self::NOW . ' UTC'))->modify("-{$hoursAgo} hours")->format('Y-m-d H:i:s.u');
        $statement = self::pdo()->prepare('INSERT INTO email_outbox (id, template, recipient_hash, payload, status, next_attempt_at, provider, sent_at)
            VALUES (:id, \'verify-email\', :hash, NULL, \'sent\', :at, :provider, :sent_at)');
        $hash = hash('sha256', $id);
        $statement->execute(['id' => $id, 'hash' => $hash, 'at' => $at, 'provider' => $provider, 'sent_at' => $at]);
        $source = $provider === 'brevo-smtp' ? 'brevo' : $provider;
        foreach ($outcomes as $i => $outcome) {
            $event = self::pdo()->prepare('INSERT INTO email_delivery_events (outbox_id, provider, outcome, occurred_at, received_at, dedupe_key)
                VALUES (:id, :provider, :outcome, :at, :at2, :key)');
            $key = hash('sha256', $id . $i);
            $event->execute(['id' => $id, 'provider' => $source, 'outcome' => $outcome, 'at' => $at, 'at2' => $at, 'key' => $key]);
        }

        return $id;
    }

    private static function pending(): void
    {
        $id = bin2hex(random_bytes(16));
        $hash = hash('sha256', $id);
        self::pdo()->prepare('INSERT INTO email_outbox (id, template, recipient_hash, payload, status, next_attempt_at)
            VALUES (:id, \'verify-email\', :hash, \'sealed\', \'pending\', :at)')->execute(['id' => $id, 'hash' => $hash, 'at' => '2026-12-12 09:00:00']);
    }
}
