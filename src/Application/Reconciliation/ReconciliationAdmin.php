<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Reconciliation;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Reconciliation\Area;
use PaxofiCloud\Domain\Reconciliation\DifferenceState;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * The Reconciliation page (THREAT-MODEL-RECONCILIATION.md RC-8 to RC-10,
 * RC-12). What staff do here marks a row and asks for a comparison; it
 * repairs nothing at any company.
 *
 * @phpstan-import-type DifferenceRow from ReconciliationStore
 */
final readonly class ReconciliationAdmin
{
    public const int PER_PAGE = 50;
    /** Older than this is no news. */
    public const int LATE_SECONDS = 36 * 3600;
    private const int NOTE_MAX = 1000;
    private const string ID = '/^[a-f0-9]{32}$/D';

    public function __construct(
        private ReconciliationStore $store,
        private StaffAuthorizer $authorizer,
        private RateLimiter $limiter,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @param array<array-key, mixed> $query state (open, seen or solved; none: all not solved), area, page
     * @return array<string, mixed>
     * @throws ReconciliationRefused|StaffPermissionDenied
     */
    public function overview(string $staffId, ClientContext $client, array $query): array
    {
        $member = $this->authorizer->authorize($staffId, Permission::ReportsView, $client);
        $state = self::text($query, 'state');
        $area = self::text($query, 'area');
        $page = self::text($query, 'page') ?? '1';
        if (($state !== null && DifferenceState::tryFrom($state) === null) || ($area !== null && Area::tryFrom($area) === null) || preg_match('/^[1-9][0-9]{0,3}$/D', $page) !== 1) {
            throw new ReconciliationRefused(ReconciliationRefused::INVALID);
        }
        $rows = $this->store->differences($state === null ? null : DifferenceState::from($state), $area === null ? null : Area::from($area), self::PER_PAGE + 1, ((int) $page - 1) * self::PER_PAGE);
        $shown = array_slice($rows, 0, self::PER_PAGE);
        $notes = $this->store->notes(array_column($shown, 'id'));
        $now = $this->clock->now();

        return [
            'sources' => array_map(static fn (array $row): array => [
                'source' => $row['source'],
                'area' => $row['area'],
                'label' => $row['label'],
                'waiting' => $row['requested_at'] !== null || $row['tried_at'] === null,
                'completed_at' => self::time($row['completed_at']),
                // RC-8: never good news by silence.
                'late' => $row['completed_at'] === null || $now->getTimestamp() - $row['completed_at']->getTimestamp() > self::LATE_SECONDS,
                'code' => $row['code'],
                'compared' => $row['compared'],
                'cut_off' => $row['cut_off'],
            ], $this->store->sources()),
            'counts' => $this->store->counts(),
            'differences' => array_map(static fn (array $row): array => self::toStaff($row, $notes[$row['id']] ?? [], $member->can(Area::from($row['area'])->permission())), $shown),
            'more' => count($rows) > self::PER_PAGE,
            'may_check' => $member->can(Permission::RefundIssue) || $member->can(Permission::ProvisioningJobManage),
        ];
    }

    /**
     * @param array<array-key, mixed> $data id, from (the state the member saw), state, note
     * @throws ReconciliationRefused|StaffPermissionDenied
     */
    public function change(string $staffId, ClientContext $client, array $data): void
    {
        $this->authorizer->authorize($staffId, Permission::ReportsView, $client);
        $id = self::text($data, 'id');
        $from = DifferenceState::tryFrom(self::text($data, 'from') ?? '');
        $to = DifferenceState::tryFrom(self::text($data, 'state') ?? '');
        if ($id === null || preg_match(self::ID, $id) !== 1) {
            throw new ReconciliationRefused(ReconciliationRefused::NOT_FOUND);
        }
        $row = $this->store->difference($id) ?? throw new ReconciliationRefused(ReconciliationRefused::NOT_FOUND);
        $this->authorizer->authorize($staffId, Area::from($row['area'])->permission(), $client);
        $note = self::text($data, 'note');
        $errors = [];
        if ($from === null || $to === null) {
            $errors['state'] = 'invalid';
        }
        if ($note !== null && (!mb_check_encoding($note, 'UTF-8') || mb_strlen($note) > self::NOTE_MAX || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $note) === 1)) {
            $errors['note'] = 'invalid';
        } elseif ($note === null && ($to === DifferenceState::Solved || $from === $to)) {
            $errors['note'] = 'required';
        }
        if ($from === null || $to === null || $errors !== []) {
            throw new ReconciliationRefused(ReconciliationRefused::INVALID, $errors);
        }
        if (!$this->store->change($id, $from, $to, $note, $staffId, $this->clock->now())) {
            throw new ReconciliationRefused(ReconciliationRefused::CHANGED);
        }
        $this->audit->record(AuditEventType::RECONCILIATION_CHANGED, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId, 'difference' => $id, 'area' => $row['area'], 'kind' => $row['kind'], 'from' => $from->value, 'to' => $to->value]);
    }

    /** @throws ReconciliationRefused|StaffPermissionDenied */
    public function check(string $staffId, ClientContext $client): void
    {
        $member = $this->authorizer->authorize($staffId, Permission::ReportsView, $client);
        if (!$member->can(Permission::RefundIssue)) {
            $this->authorizer->authorize($staffId, Permission::ProvisioningJobManage, $client);
        }
        // One for everybody: it makes the workers read every company's list.
        $retry = $this->limiter->hit('staff:reconciliation:check', 1, 3600);
        if ($retry > 0) {
            throw new ReconciliationRefused(ReconciliationRefused::TOO_SOON, retryAfter: $retry);
        }
        $this->store->request($this->clock->now());
        $this->audit->record(AuditEventType::RECONCILIATION_REQUESTED, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId]);
    }

    /**
     * @param DifferenceRow $row
     * @param list<array{name: string, body: string, created_at: \DateTimeImmutable}> $notes
     * @return array<string, mixed>
     */
    private static function toStaff(array $row, array $notes, bool $mayChange): array
    {
        unset($row['source']);

        return [
            'first_seen_at' => self::time($row['first_seen_at']),
            'last_seen_at' => self::time($row['last_seen_at']),
            'state_changed_at' => self::time($row['state_changed_at']),
            'may_change' => $mayChange,
            'notes' => array_map(static fn (array $note): array => ['created_at' => self::time($note['created_at'])] + $note, $notes),
        ] + $row;
    }

    private static function time(?\DateTimeImmutable $at): ?string
    {
        return $at?->format(\DATE_ATOM);
    }

    /** @param array<array-key, mixed> $data */
    private static function text(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
