<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Contracts\EmailRetentionStore;
use PaxofiCloud\Application\Email\EmailRetention;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Email\MysqlEmailRetention;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;

/** Email threat model E-16, M-25 and M-26 on real MySQL 8.4. */
final class EmailRetentionIntegrationTest extends IntegrationTestCase
{
    private const string NOW = '2026-12-12 01:00:00.000000';

    private MysqlEmailRetention $store;
    private EmailRetention $retention;
    private InMemoryAuditLog $audit;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $app = AppFactory::create(self::basePath());
        $connection = Resolve::get($app->container(), Connection::class);
        $repository = Resolve::get($app->container(), Repository::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));

        $clock = new FixedClock(new \DateTimeImmutable(self::NOW . ' UTC'));
        $logger = new RecordingLogger();
        $this->audit = new InMemoryAuditLog();
        $this->store = new MysqlEmailRetention($connection, $repository);
        $this->retention = new EmailRetention($this->store, new AuditTrail($this->audit, $clock, $logger), $clock, $logger);
    }

    public function testDeletesOnlyFinishedRowsPastTheirPeriodWithTheirReports(): void
    {
        $oldSent = self::row('sent', daysAgo: 91, events: 3);
        $edgeSent = self::row('sent', daysAgo: 89, events: 1);
        $oldDead = self::row('dead', daysAgo: 120, events: 0);
        $newDead = self::row('dead', daysAgo: 10, events: 0);
        $oldPending = self::row('pending', daysAgo: 400, events: 0);
        $oldSending = self::row('sending', daysAgo: 400, events: 0);

        $run = $this->retention->run();

        self::assertSame([1, 1, 3, true, false], [$run->sent, $run->dead, $run->events, $run->complete, $run->failed]);
        self::assertEqualsCanonicalizing([$edgeSent, $newDead, $oldPending, $oldSending], self::ids('SELECT id FROM email_outbox'));
        self::assertSame([$edgeSent], self::ids('SELECT DISTINCT outbox_id AS id FROM email_delivery_events'));
        self::assertNotContains($oldSent, self::ids('SELECT id FROM email_outbox'));
        self::assertNotContains($oldDead, self::ids('SELECT id FROM email_outbox'));
        self::assertSame(['sent' => 1, 'dead' => 1, 'events' => 3, 'notices' => 0, 'complete' => true, 'sent_days' => 90, 'dead_days' => 90], $this->audit->events[0]->details);
    }

    public function testUnsentMailIsNeverDeletedHoweverOld(): void
    {
        self::row('pending', daysAgo: 3650, events: 0);
        self::row('sending', daysAgo: 3650, events: 0);

        self::assertSame(0, $this->retention->run()->deleted());
        self::assertSame(2, count(self::ids('SELECT id FROM email_outbox')));
        self::assertSame([], $this->audit->events);
    }

    public function testBatchesAreBoundedAndOldestFirst(): void
    {
        $total = EmailRetentionStore::BATCH_SIZE + 2;
        self::pdo()->exec('SET SESSION cte_max_recursion_depth = 10000');
        self::pdo()->exec("INSERT INTO email_outbox (id, template, recipient_hash, payload, status, next_attempt_at, provider, sent_at, updated_at)
            WITH RECURSIVE n (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$total})
            SELECT LPAD(HEX(i), 32, '0'), 'verify-email', REPEAT('a', 64), NULL, 'sent', '2026-01-01', 'brevo',
                   TIMESTAMPADD(SECOND, i, '2026-01-01 00:00:00'), '2026-01-01'
            FROM n");

        $first = $this->store->deleteSentBefore(new \DateTimeImmutable(self::NOW . ' UTC'));
        self::assertSame(EmailRetentionStore::BATCH_SIZE, $first->rows);
        self::assertSame([str_pad(dechex(EmailRetentionStore::BATCH_SIZE + 1), 32, '0', STR_PAD_LEFT), str_pad(dechex($total), 32, '0', STR_PAD_LEFT)], array_map('strtolower', self::ids('SELECT id FROM email_outbox ORDER BY sent_at')));

        self::assertSame(2, $this->store->deleteSentBefore(new \DateTimeImmutable(self::NOW . ' UTC'))->rows);
        self::assertSame(0, $this->store->deleteSentBefore(new \DateTimeImmutable(self::NOW . ' UTC'))->rows);
    }

    private static function row(string $status, int $daysAgo, int $events): string
    {
        $id = bin2hex(random_bytes(16));
        $at = (new \DateTimeImmutable(self::NOW . ' UTC'))->modify("-{$daysAgo} days")->format('Y-m-d H:i:s.u');
        $final = $status === 'sent' || $status === 'dead';
        $statement = self::pdo()->prepare('INSERT INTO email_outbox (id, template, recipient_hash, payload, status, next_attempt_at, provider, sent_at, created_at, updated_at)
            VALUES (:id, \'verify-email\', :hash, :payload, :status, :at, :provider, :sent_at, :at2, :at3)');
        $statement->execute([
            'id' => $id,
            'hash' => hash('sha256', $id),
            'payload' => $final ? null : 'sealed',
            'status' => $status,
            'at' => $at,
            'provider' => $status === 'sent' ? 'brevo' : null,
            'sent_at' => $status === 'sent' ? $at : null,
            'at2' => $at,
            'at3' => $at,
        ]);
        for ($i = 0; $i < $events; $i++) {
            $event = self::pdo()->prepare('INSERT INTO email_delivery_events (outbox_id, provider, outcome, occurred_at, received_at, dedupe_key)
                VALUES (:id, \'brevo\', \'delivered\', :at, :at2, :key)');
            $key = hash('sha256', $id . $i);
            $event->execute(['id' => $id, 'at' => $at, 'at2' => $at, 'key' => $key]);
        }

        return $id;
    }

    /** @return list<string> */
    private static function ids(string $sql): array
    {
        $statement = self::pdo()->query($sql);
        self::assertNotFalse($statement);

        return array_values(array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $statement->fetchAll(\PDO::FETCH_COLUMN)));
    }
}
