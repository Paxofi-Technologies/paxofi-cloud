<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Staff\SignIn;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\StaffCredentialStore;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;

/**
 * Makes every staff recovery-code change visible (THREAT-MODEL-IDENTITY.md
 * §6.28, T-61, T-62): an audit event and an email to the member with the
 * device, location, IP and time. Never the code itself. The email is best
 * effort: the change has already happened, so a failure is logged, not thrown.
 */
final readonly class StaffRecoveryCodeAlerts
{
    public function __construct(
        private StaffCredentialStore $credentials,
        private AuditTrail $audit,
        private EmailOutbox $outbox,
        private Clock $clock,
        private Logger $logger,
    ) {
    }

    public function used(string $staffId, ClientContext $client): void
    {
        $this->audit->record(AuditEventType::STAFF_RECOVERY_CODE_USED, AuditEvent::SUCCESS, $client, details: [
            'subject' => $staffId,
            'via' => 'step_up',
            'left' => $this->credentials->recoveryCodesLeft($staffId),
        ]);
        $this->email($staffId, 'recovery_code_used', $client);
    }

    public function regenerated(string $staffId, ClientContext $client): void
    {
        $this->audit->record(AuditEventType::STAFF_RECOVERY_CODES_REGENERATED, AuditEvent::SUCCESS, $client, details: ['subject' => $staffId]);
        $this->email($staffId, 'recovery_codes_regenerated', $client);
    }

    private function email(string $staffId, string $change, ClientContext $client): void
    {
        try {
            $member = $this->credentials->member($staffId);
            if ($member === null) {
                return;
            }
            $this->outbox->enqueue(new EmailAddress($member['email']), EmailTemplates::STAFF_SECURITY_CHANGE, [
                'name' => $member['full_name'],
                'change' => $change,
                'device' => $client->device()->label(),
                'location' => $client->location(),
                'ip' => $client->ip,
                'time' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('staff_recovery_alert.failed', ['change' => $change, 'error' => $e::class]);
        }
    }
}
