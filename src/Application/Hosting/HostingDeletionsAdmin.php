<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\ExclusiveLock;
use PaxofiCloud\Application\Contracts\HostingDeletionStore;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * "Ready to delete" (THREAT-MODEL-HOSTING.md HO-83): staff approve which ended
 * accounts are deleted. This stores the approval and nothing else; the worker
 * looks at each one again before it calls a server.
 */
final readonly class HostingDeletionsAdmin
{
    /** For the whole company, per day in Lagos. */
    public const int PER_DAY = 20;
    private const int LIMIT = 100;
    private const int RECENT = 20;
    private const string LOCK = 'hosting-deletion-approvals';

    public function __construct(private StaffAuthorizer $authorizer, private HostingDeletionStore $deletions, private HostingStepUp $stepUp, private ExclusiveLock $lock, private Clock $clock, private AuditTrail $audit, private SwitchReader $switches)
    {
    }

    /**
     * @return array{ready: list<array<string, mixed>>, recent: list<array<string, mixed>>, switched_on: bool, per_day: int, left_today: int}
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function overview(string $staffId, ClientContext $client): array
    {
        $this->authorizer->authorize($staffId, Permission::HostingDelete, $client);

        return [
            'ready' => array_map(static fn (array $r): array => [
                'ended_at' => $r['ended_at']->format(\DATE_ATOM),
                'kept_until' => $r['kept_until']->format(\DATE_ATOM),
                'noticed_at' => $r['noticed_at']->format(\DATE_ATOM),
                'backup_on' => $r['backup_on']?->format('Y-m-d'),
            ] + $r, $this->deletions->ready($staffId, $this->clock->now(), self::LIMIT)),
            'recent' => array_map(static fn (array $r): array => ['approved_at' => $r['approved_at']->format(\DATE_ATOM), 'changed_at' => $r['changed_at']->format(\DATE_ATOM)] + $r, $this->deletions->recent(self::RECENT)),
            'switched_on' => $this->switches->isOn(OperatingSwitch::HostingDeletions),
            'per_day' => self::PER_DAY,
            'left_today' => max(0, self::PER_DAY - $this->deletions->approvedSince($this->today())),
        ];
    }

    /**
     * @param array<array-key, mixed> $input service_ids, code
     * @throws HostingChangeRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function approve(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::HostingDelete, $client);
        $this->stepUp->verify($staffId, $input['code'] ?? null, $client);
        $ids = [];
        foreach (is_array($input['service_ids'] ?? null) ? $input['service_ids'] : [] as $id) {
            if (!is_string($id) || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1 || in_array($id, $ids, true)) {
                throw new HostingChangeRefused(HostingChangeRefused::INVALID);
            }
            $ids[] = $id;
        }
        if (count($input) !== 2 || $ids === []) {
            throw new HostingChangeRefused(HostingChangeRefused::INVALID);
        }
        // One approval at a time, so two together cannot pass the daily limit.
        if (!$this->lock->acquire(self::LOCK)) {
            throw new HostingChangeRefused(HostingChangeRefused::CHANGED_ELSEWHERE);
        }
        try {
            $result = $this->deletions->approve($ids, $staffId, $this->clock->now(), $this->today(), self::PER_DAY);
        } finally {
            $this->lock->release(self::LOCK);
        }
        if ($result !== HostingDeletionStore::DONE) {
            throw new HostingChangeRefused(match ($result) {
                HostingDeletionStore::OWN_STOP => HostingChangeRefused::OWN_STOP,
                HostingDeletionStore::DAILY_LIMIT => HostingChangeRefused::DAILY_LIMIT,
                default => HostingChangeRefused::CHANGED_ELSEWHERE,
            });
        }
        foreach ($ids as $id) {
            $this->audit->record(AuditEventType::HOSTING_DELETION_APPROVED, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId, 'service' => $id]);
        }
    }

    private function today(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('Africa/Lagos'))->setTime(0, 0);
    }
}
