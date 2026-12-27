<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Email;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\EmailRetentionStore;
use PaxofiCloud\Application\Email\RetentionBatch;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * MySQL retention for the outbox (email threat model E-16, M-26, M-27).
 * Each batch is one short transaction: lock at most BATCH_SIZE of the oldest
 * finished rows, then delete them one by one by id with the status repeated,
 * so a row that is not `sent` (or `dead`) can never be deleted. The delivery
 * events of a row are counted while it is locked (a report insert needs a
 * shared lock on its outbox row, so none can slip in) and removed by the
 * foreign key's ON DELETE CASCADE; the runtime user has no DELETE on them.
 */
final readonly class MysqlEmailRetention implements EmailRetentionStore
{
    private const string TIME = 'Y-m-d H:i:s.u';

    private const string SELECT_SENT = 'SELECT o.id, (SELECT COUNT(*) FROM email_delivery_events e WHERE e.outbox_id = o.id) AS events
         FROM email_outbox o
         WHERE o.status = \'sent\' AND o.sent_at < :cutoff
         ORDER BY o.sent_at, o.id LIMIT ' . self::BATCH_SIZE . ' FOR UPDATE';

    private const string SELECT_DEAD = 'SELECT o.id, (SELECT COUNT(*) FROM email_delivery_events e WHERE e.outbox_id = o.id) AS events
         FROM email_outbox o
         WHERE o.status = \'dead\' AND o.updated_at < :cutoff
         ORDER BY o.updated_at, o.id LIMIT ' . self::BATCH_SIZE . ' FOR UPDATE';

    private const string DELETE_SENT = 'DELETE FROM email_outbox WHERE id = :id AND status = \'sent\'';
    private const string DELETE_DEAD = 'DELETE FROM email_outbox WHERE id = :id AND status = \'dead\'';

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function deleteSentBefore(\DateTimeImmutable $cutoff): RetentionBatch
    {
        return $this->batch(self::SELECT_SENT, self::DELETE_SENT, $cutoff);
    }

    public function deleteDeadBefore(\DateTimeImmutable $cutoff): RetentionBatch
    {
        return $this->batch(self::SELECT_DEAD, self::DELETE_DEAD, $cutoff);
    }

    public function deleteNoticesBefore(\DateTimeImmutable $cutoff): RetentionBatch
    {
        $before = ['cutoff' => $cutoff->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME)];
        $rows = $this->connection->execute('DELETE FROM customer_notices WHERE created_at < :cutoff ORDER BY created_at LIMIT ' . self::BATCH_SIZE, $before);
        if ($rows < self::BATCH_SIZE) {
            // Never more than one batch each, and less than a full batch only when both are done.
            $rows += $this->connection->execute('DELETE FROM staff_notices WHERE created_at < :cutoff ORDER BY created_at LIMIT ' . self::BATCH_SIZE, $before);
        }

        return new RetentionBatch($rows, 0);
    }

    private function batch(string $select, string $delete, \DateTimeImmutable $cutoff): RetentionBatch
    {
        $rows = 0;
        $events = 0;
        $this->connection->beginTransaction();
        try {
            $found = $this->repository->fetchAll($select, ['cutoff' => $cutoff->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME)]);
            foreach ($found as $row) {
                if ($this->connection->execute($delete, ['id' => Row::string($row, 'id')]) === 1) {
                    $rows++;
                    $events += Row::int($row, 'events');
                }
            }
            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();

            throw $e;
        }

        return new RetentionBatch($rows, $events);
    }
}
