<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Staff;

use PaxofiCloud\Application\Contracts\AttentionCountSource;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Identity\MfaReset\MfaResets;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * The counts beside menu pages in the staff console (identity §6.39, T-86).
 * The roles are read again here, after the admin gate, and only the pages
 * the member holds every permission for are counted and returned. A page
 * the member may not open is simply left out: nothing is refused, so
 * nothing is audited, because the console asks on every page change.
 */
final readonly class AttentionCounts
{
    public function __construct(
        private StaffDirectory $directory,
        private AttentionCountSource $source,
        private Clock $clock,
    ) {
    }

    /** @return array{counts: array<string, int>, counted_at: string} */
    public function forStaff(string $staffId): array
    {
        $now = $this->clock->now();
        $counts = [];
        if ($this->directory->status($staffId) === 'active') {
            $principal = new StaffPrincipal($staffId, $this->directory->activeRoles($staffId));
            foreach (AttentionArea::cases() as $area) {
                if (self::holdsAll($principal, $area)) {
                    $counts[$area->value] = $this->count($area, $principal, $staffId, $now);
                }
            }
        }

        return [
            'counts' => $counts,
            'counted_at' => $now->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
        ];
    }

    private static function holdsAll(StaffPrincipal $principal, AttentionArea $area): bool
    {
        foreach ($area->needs() as $permission) {
            if (!$principal->can($permission)) {
                return false;
            }
        }
        $any = $area->actsWithAnyOf();
        foreach ($any as $permission) {
            if ($principal->can($permission)) {
                return true;
            }
        }

        return $any === [];
    }

    private function count(AttentionArea $area, StaffPrincipal $principal, string $staffId, \DateTimeImmutable $now): int
    {
        return match ($area) {
            AttentionArea::Support => $this->source->supportWaiting(),
            AttentionArea::AbuseReports => $this->source->abuseReportsWaiting(),
            // Only the kinds of order work this member may act on: holds and jobs, or recording outside refunds.
            AttentionArea::Orders => $this->source->ordersNeedingStaff(
                $principal->can(Permission::ProvisioningJobManage),
                $principal->can(Permission::RefundIssue),
            ),
            AttentionArea::Refunds => $this->source->refundsToDecide($staffId),
            AttentionArea::ExistingDomains => $this->source->domainProposalsToDecide($staffId),
            // T-81: the same window the approval itself uses.
            AttentionArea::MfaResets => $this->source->mfaResetsToApprove($staffId, $now->modify('-' . MfaResets::APPROVAL_WINDOW_SECONDS . ' seconds')),
            AttentionArea::Reconciliation => $this->source->reconciliationOpen(),
            AttentionArea::Switches => $this->source->switchRequestsToApprove($staffId, $now),
            AttentionArea::Staff => $this->source->staffGrantsToApprove($staffId),
        };
    }
}
