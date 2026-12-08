<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Registrar;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\ApiCheckStore;
use PaxofiCloud\Application\Registrar\ApiCheckRun;
use PaxofiCloud\Application\Registrar\ApiProbeResult;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * MySQL registrar API checks (migration 0033, GO-10). A check and its calls
 * are written in one transaction and never edited. Shapes only, no values.
 */
final readonly class MysqlApiCheckStore implements ApiCheckStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
    ) {
    }

    public function save(ApiCheckRun $run): void
    {
        $this->transactions->transaction(function () use ($run): void {
            $this->connection->execute(
                'INSERT INTO registrar_api_checks (id, provider, trigger_kind, checked_at, outcome, reason) VALUES (:id, :provider, :trigger, :at, :outcome, :reason)',
                [
                    'id' => $run->id,
                    'provider' => $run->provider,
                    'trigger' => $run->trigger,
                    'at' => $run->checkedAt->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT),
                    'outcome' => $run->failure === null ? 'done' : 'failed',
                    'reason' => $run->failure,
                ],
            );
            foreach ($run->items as $seq => $item) {
                $this->connection->execute(
                    'INSERT INTO registrar_api_check_items (check_id, seq, operation, http_status, outcome, content_kind, body_bytes, shape)
                     VALUES (:id, :seq, :operation, :status, :outcome, :content, :bytes, :shape)',
                    [
                        'id' => $run->id,
                        'seq' => $seq,
                        'operation' => $item->operation,
                        'status' => $item->status,
                        'outcome' => $item->outcome,
                        'content' => $item->content,
                        'bytes' => $item->bytes,
                        'shape' => $item->shape,
                    ],
                );
            }
        });
    }

    public function latest(string $provider): ?ApiCheckRun
    {
        $row = $this->repository->fetchAll(
            'SELECT id, trigger_kind, checked_at, reason FROM registrar_api_checks WHERE provider = :provider ORDER BY checked_at DESC, id DESC LIMIT 1',
            ['provider' => $provider],
        )[0] ?? null;
        if ($row === null) {
            return null;
        }
        $id = Row::string($row, 'id');
        $items = [];
        foreach ($this->repository->fetchAll(
            'SELECT operation, http_status, outcome, content_kind, body_bytes, shape FROM registrar_api_check_items WHERE check_id = :id ORDER BY seq',
            ['id' => $id],
        ) as $item) {
            $shape = $item['shape'] ?? null;
            $items[] = new ApiProbeResult(
                Row::string($item, 'operation'),
                Row::int($item, 'http_status'),
                Row::string($item, 'outcome'),
                Row::string($item, 'content_kind'),
                Row::int($item, 'body_bytes'),
                is_string($shape) ? $shape : null,
            );
        }
        $reason = $row['reason'] ?? null;

        return new ApiCheckRun(
            $id,
            $provider,
            Row::string($row, 'trigger_kind'),
            new \DateTimeImmutable(Row::string($row, 'checked_at'), new \DateTimeZone('UTC')),
            is_string($reason) ? $reason : null,
            $items,
        );
    }
}
