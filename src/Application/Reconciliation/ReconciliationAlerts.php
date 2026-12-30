<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Reconciliation;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Domain\Reconciliation\Source;
use PaxofiCloud\Domain\Staff\Permission;
use PaxofiCloud\Domain\Staff\StaffRole;

/** THREAT-MODEL-RECONCILIATION.md RC-11: how many serious differences, never what they are. */
final readonly class ReconciliationAlerts
{
    public function __construct(private StaffDirectory $staff, private EmailOutbox $outbox, private Logger $logger)
    {
    }

    public function tell(Source $source, int $serious): void
    {
        if ($serious === 0) {
            return;
        }
        $people = $this->staff->activeHoldersOf(self::rolesWith($source->area->permission()));
        if ($people === []) {
            $people = $this->staff->activeHoldersOf(self::rolesWith(Permission::StaffManage));
        }
        foreach ($people as $member) {
            $this->outbox->enqueue(new EmailAddress($member['email']), EmailTemplates::RECONCILIATION_SERIOUS, [
                'name' => $member['full_name'],
                'area' => $source->area->value,
                'number' => (string) $serious,
            ]);
        }
        $this->logger->warning('reconciliation.serious', ['source' => $source->id, 'number' => $serious]);
    }

    /** @return list<StaffRole> */
    private static function rolesWith(Permission $permission): array
    {
        return array_values(array_filter(StaffRole::cases(), static fn (StaffRole $role): bool => in_array($permission, $role->permissions(), true)));
    }
}
