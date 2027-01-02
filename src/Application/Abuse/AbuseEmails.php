<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Abuse;

use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Support\SupportEmails;
use PaxofiCloud\Domain\Staff\Permission;
use PaxofiCloud\Domain\Staff\StaffRole;

/** The emails about reports (THREAT-MODEL-ABUSE-REPORTS.md AB-5, AB-10, AB-11): never a word anybody else wrote. */
final readonly class AbuseEmails
{
    public const int RECEIPTS_PER_ADDRESS = 3;
    public const int RECEIPTS_PER_DAY = 200;
    public const int STAFF_PER_HOUR = 20;

    public function __construct(private StaffDirectory $directory, private EmailOutbox $outbox, private RateLimiter $limiter)
    {
    }

    /** AB-5: none when the address had its share today. The report is kept either way. */
    public function receipt(AbuseReport $report): void
    {
        $to = new EmailAddress($report->reporterEmail);
        if ($this->limiter->hit('abuse:receipt:' . $to->hash(), self::RECEIPTS_PER_ADDRESS, 86400) > 0 || $this->limiter->hit('abuse:receipts', self::RECEIPTS_PER_DAY, 86400) > 0) {
            return;
        }
        $this->outbox->enqueue($to, EmailTemplates::ABUSE_RECEIPT, ['reference' => $report->reference]);
    }

    public function arrived(AbuseReport $report): void
    {
        if ($this->limiter->hit('abuse:staff-email', self::STAFF_PER_HOUR, 3600) > 0) {
            return;
        }
        $team = $this->directory->activeHoldersOf([StaffRole::Abuse]);
        $this->tell($team === [] ? $this->managers() : $team, ['event' => 'arrived', 'reference' => $report->reference, 'kind' => $report->kind->value]);
    }

    /** @return int how many were told */
    public function missed(int $reports): int
    {
        return $this->tell(array_values(array_column([...$this->directory->activeHoldersOf([StaffRole::Abuse]), ...$this->managers()], null, 'id')), ['event' => 'missed', 'number' => (string) $reports]);
    }

    /** @return list<array{id: string, email: string, full_name: string}> */
    private function managers(): array
    {
        return $this->directory->activeHoldersOf(SupportEmails::rolesWith(Permission::StaffManage));
    }

    /**
     * @param list<array{id: string, email: string, full_name: string}> $people
     * @param array<string, string> $parameters
     */
    private function tell(array $people, array $parameters): int
    {
        foreach ($people as $member) {
            $this->outbox->enqueue(new EmailAddress($member['email']), EmailTemplates::ABUSE_STAFF, ['name' => $member['full_name']] + $parameters);
        }

        return count($people);
    }
}
