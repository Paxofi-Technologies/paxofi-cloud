<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Provisioning;

use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Domain\Provisioning\StaffJobAction;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * The staff view of an order's provisioning jobs and their timeline
 * (THREAT-MODEL-PROVISIONING.md PV-12, PV-13). Read only; only fixed codes
 * and the short provider reference are shown, never provider text.
 */
final readonly class MysqlProvisioningTimeline
{
    public function __construct(private Repository $repository)
    {
    }

    /**
     * @return list<array{
     *     id: string, line_no: int, domain: string, kind: string, state: string, attempts: int, uncertain: bool,
     *     loss_approved: bool, actions: list<string>, next_attempt_at: ?string, last_code: ?string, provider_ref: ?string, created_at: string, state_changed_at: string,
     *     events: list<array{at: string, event: string, attempt: int, code: ?string}>
     * }>
     */
    public function forOrder(string $orderId): array
    {
        $rows = $this->repository->fetchAll(
            'SELECT j.id, j.line_no, l.domain, j.kind, j.state, j.attempts, j.uncertain, j.loss_approved, j.next_attempt_at, j.last_code, j.provider_ref, j.created_at, j.state_changed_at
             FROM provisioning_jobs j JOIN order_lines l ON l.order_id = j.order_id AND l.line_no = j.line_no
             WHERE j.order_id = :id ORDER BY j.line_no, j.kind',
            ['id' => $orderId],
        );
        if ($rows === []) {
            return [];
        }
        /** @var array<string, list<array{at: string, event: string, attempt: int, code: ?string}>> $events */
        $events = [];
        foreach ($this->repository->fetchAll(
            'SELECT e.job_id, e.at, e.event, e.attempt, e.code FROM provisioning_job_events e JOIN provisioning_jobs j ON j.id = e.job_id
             WHERE j.order_id = :id ORDER BY e.id LIMIT 500',
            ['id' => $orderId],
        ) as $event) {
            $events[Row::string($event, 'job_id')][] = [
                'at' => self::iso(Row::string($event, 'at')) ?? '',
                'event' => Row::string($event, 'event'),
                'attempt' => Row::int($event, 'attempt'),
                'code' => self::nullable($event['code'] ?? null),
            ];
        }
        $jobs = [];
        foreach ($rows as $row) {
            $id = Row::string($row, 'id');
            $uncertain = Row::int($row, 'uncertain') === 1;
            $lastCode = self::nullable($row['last_code'] ?? null);
            // PV-32: only a job that needs staff offers actions; the service checks them again.
            $actions = Row::string($row, 'state') === JobState::NeedsStaff->value
                ? array_map(static fn (StaffJobAction $a): string => $a->value, StaffJobAction::offeredFor($lastCode, $uncertain))
                : [];
            $jobs[] = [
                'id' => $id,
                'line_no' => Row::int($row, 'line_no'),
                'domain' => Row::string($row, 'domain'),
                'kind' => Row::string($row, 'kind'),
                'state' => Row::string($row, 'state'),
                'attempts' => Row::int($row, 'attempts'),
                'uncertain' => $uncertain,
                'loss_approved' => Row::int($row, 'loss_approved') === 1,
                'actions' => $actions,
                'next_attempt_at' => self::iso($row['next_attempt_at'] ?? null),
                'last_code' => $lastCode,
                'provider_ref' => self::nullable($row['provider_ref'] ?? null),
                'created_at' => self::iso(Row::string($row, 'created_at')) ?? '',
                'state_changed_at' => self::iso(Row::string($row, 'state_changed_at')) ?? '',
                'events' => $events[$id] ?? [],
            ];
        }

        return $jobs;
    }

    private static function nullable(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function iso(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->format(\DATE_ATOM);
    }
}
