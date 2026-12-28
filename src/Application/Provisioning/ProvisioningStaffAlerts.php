<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning;

use Paxofi\Core\Contracts\Logger;
use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\ProvisioningAlertStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Domain\Providers\ProviderConnection;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Staff\Permission;
use PaxofiCloud\Domain\Staff\StaffRole;

/**
 * Tells staff when a provisioning job or an automatic refund needs a person
 * (THREAT-MODEL-PROVISIONING.md PV-41 to PV-47), or an order is held for
 * review (PV-67 to PV-70). Order numbers and fixed
 * codes only. At most one alert per order and type a day and 20 an hour;
 * a daily summary covers whatever was capped or lost. Every method is best
 * effort: it never throws and never changes the job or the order (PV-46).
 *
 * Not readonly: it remembers the day its summary was handled, so the
 * worker loop does not ask Redis every second.
 */
final class ProvisioningStaffAlerts
{
    public const string JOB = 'job';
    public const string COMPENSATION = 'compensation';
    public const string REGISTRAR = 'registrar';
    public const string FAILOVER = 'failover';
    public const string REGISTRY_GONE = 'registry_gone';
    public const string REGISTRY_DIFFERS = 'registry_differs';
    public const string RENEWED_UNPAID = 'renewed_unpaid';
    public const string FRAUD_HOLD = 'fraud_hold';
    public const string PRIVACY_CHANGE = 'privacy_change';
    public const string NAMESERVER_CHANGE = 'nameserver_change';
    public const string RESTORE_REQUEST = 'restore_request';
    public const string DNS_CHANGE = 'dns_change';
    public const string LOCK_REQUEST = 'lock_request';
    public const string CONTACT_CHANGE = 'contact_change';
    public const string HOSTING_RENEWAL = 'hosting_renewal';
    public const string HOSTING_STATE = 'hosting_state';
    public const string HOSTING_DELETION = 'hosting_deletion';
    public const string HOSTING_HELD = 'hosting_held';
    public const string HOSTING_TOKEN = 'hosting_token';
    public const string CREDENTIAL_REVIEW = 'credential_review';
    public const int HOURLY_CAP = 20;
    public const int SUMMARY_HOUR_UTC = 7;
    private const int CLAIM_SECONDS = 93600;
    private const string KEY_PREFIX = 'pc:provisioning:alert:';
    private const string CODE = '/^[a-z][a-z_]{0,31}$/';
    /** The format EmailTemplates reads times in. */
    private const string TIME_FORMAT = 'Y-m-d\TH:i:s\Z';

    private ?string $summaryDay = null;

    public function __construct(
        private readonly ProvisioningAlertStore $store,
        private readonly StaffDirectory $staff,
        private readonly EmailOutbox $outbox,
        private readonly RedisClient $redis,
        private readonly RateLimiter $limiter,
        private readonly AuditTrail $audit,
        private readonly Clock $clock,
        private readonly Logger $logger,
    ) {
    }

    /** PV-41 (a): the worker has just recorded this job as needs_staff. */
    public function jobNeedsStaff(string $orderId, JobKind $kind, string $code, bool $uncertain): void
    {
        $this->alert(self::JOB, $orderId, $code, $uncertain, $kind, Permission::ProvisioningJobManage);
    }

    /** PV-119: the provider worker has just recorded a WHOIS privacy change as needs_staff. */
    public function privacyChangeNeedsStaff(string $orderId, string $code): void
    {
        $this->alert(self::PRIVACY_CHANGE, $orderId, $code, false, null, Permission::ProvisioningJobManage);
    }

    /** PV-231: a customer has just asked staff to restore a domain on this order. */
    public function restoreRequested(string $orderId): void
    {
        $this->alert(self::RESTORE_REQUEST, $orderId, 'restore_requested', false, null, Permission::ProvisioningJobManage);
    }

    /** PV-172: the provider worker has just recorded a name server change as needs_staff. */
    public function nameServerChangeNeedsStaff(string $orderId, string $code): void
    {
        $this->alert(self::NAMESERVER_CHANGE, $orderId, $code, false, null, Permission::ProvisioningJobManage);
    }

    /** PV-325: the provider worker has just recorded a contact change as needs_staff. */
    public function contactChangeNeedsStaff(string $orderId, string $code): void
    {
        $this->alert(self::CONTACT_CHANGE, $orderId, $code, false, null, Permission::ProvisioningJobManage);
    }

    /** PV-286: the provider worker has just recorded a lock or transfer code request as needs_staff. */
    public function lockRequestNeedsStaff(string $orderId, string $code): void
    {
        $this->alert(self::LOCK_REQUEST, $orderId, $code, false, null, Permission::ProvisioningJobManage);
    }

    /** DM-1: the provider worker has just recorded a DNS change as needs_staff. */
    public function dnsChangeNeedsStaff(string $orderId, string $code): void
    {
        $this->alert(self::DNS_CHANGE, $orderId, $code, false, null, Permission::ProvisioningJobManage);
    }

    /** THREAT-MODEL-HOSTING.md HO-45: hosting sold on this order has to be renewed and no invoice could be made. */
    public function hostingNotRenewed(string $orderId, string $code): void
    {
        $this->alert(self::HOSTING_RENEWAL, $orderId, $code, false, null, Permission::CatalogueManage);
    }

    /** THREAT-MODEL-HOSTING.md HO-52, HO-64: hosting sold on this order could not be suspended or brought back on its server. */
    public function hostingStateNeedsStaff(string $orderId, string $code): void
    {
        $this->alert(self::HOSTING_STATE, $orderId, $code, false, null, Permission::ProvisioningJobManage);
    }

    /** THREAT-MODEL-HOSTING.md HO-89: an approved deletion did not go as expected, so no more are made today. */
    public function hostingDeletionNeedsStaff(string $orderId, string $code): void
    {
        $this->alert(self::HOSTING_DELETION, $orderId, $code, false, null, Permission::HostingDelete);
    }

    /** THREAT-MODEL-HOSTING.md HO-51: too many services were due to be suspended in one day, so none was. */
    public function hostingSuspensionsHeld(int $wanted, int $running): void
    {
        try {
            $now = $this->utcNow();
            if (!$this->claim(self::HOSTING_HELD, 'all', $now)) {
                return;
            }
            $sent = $this->send([Permission::ServiceSuspendBilling], EmailTemplates::HOSTING_SUSPENSIONS_HELD, [
                'wanted' => (string) $wanted,
                'running' => (string) $running,
                'time' => $now->format(self::TIME_FORMAT),
            ]);
            $this->record(['alert' => self::HOSTING_HELD, 'wanted' => $wanted, 'running' => $running, 'members' => $sent]);
        } catch (\Throwable $e) {
            $this->logger->error('provisioning.staff_alert_failed', ['alert' => self::HOSTING_HELD, 'error' => $e::class]);
        }
    }

    /** THREAT-MODEL-HOSTING.md HO-78: a hosting server's token runs out soon, or has. */
    public function hostingTokenExpires(string $serverId, string $serverName, string $expiresOn, int $daysLeft, bool $deletes = false): void
    {
        try {
            $now = $this->utcNow();
            if (!$this->claim(self::HOSTING_TOKEN, $serverId . ($deletes ? '-delete' : ''), $now)) {
                return;
            }
            $sent = $this->send([Permission::ProviderCredentialsManage], EmailTemplates::HOSTING_TOKEN_EXPIRES, [
                'server' => $serverName,
                'expires_on' => $expiresOn,
                'days' => (string) max(0, $daysLeft),
                'use' => $deletes ? 'delete' : 'all',
            ]);
            $this->record(['alert' => self::HOSTING_TOKEN, 'server' => $serverId, 'days' => $daysLeft, 'members' => $sent]);
        } catch (\Throwable $e) {
            $this->logger->error('provisioning.staff_alert_failed', ['alert' => self::HOSTING_TOKEN, 'error' => $e::class]);
        }
    }

    /** THREAT-MODEL-DEPLOY-PIPELINE.md SA-1: a provider or payment gateway key should be replaced soon, or should have been. */
    public function credentialReviewDue(ProviderConnection $provider, string $reviewOn, int $daysLeft): void
    {
        try {
            $now = $this->utcNow();
            if (!$this->claim(self::CREDENTIAL_REVIEW, $provider->value, $now)) {
                return;
            }
            $sent = $this->send([Permission::ProviderCredentialsManage], EmailTemplates::CREDENTIAL_REVIEW_DUE, [
                'provider' => $provider->value,
                'review_on' => $reviewOn,
                'days' => (string) max(-1, $daysLeft),
            ]);
            $this->record(['alert' => self::CREDENTIAL_REVIEW, 'provider' => $provider->value, 'days' => $daysLeft, 'members' => $sent]);
        } catch (\Throwable $e) {
            $this->logger->error('provisioning.staff_alert_failed', ['alert' => self::CREDENTIAL_REVIEW, 'error' => $e::class]);
        }
    }

    /** PV-41 (b): the payments worker has just recorded a compensation that needs staff. */
    public function compensationNeedsStaff(string $orderId, string $code): void
    {
        $this->alert(self::COMPENSATION, $orderId, $code, false, null, Permission::RefundIssue);
    }

    /**
     * PV-67: the starter has just held this order for review. Sent to those who can release it
     * and those who can cancel and refund it (PV-68).
     */
    public function orderHeld(string $orderId): void
    {
        $this->alert(self::FRAUD_HOLD, $orderId, 'flagged_for_review', false, null, Permission::ProvisioningJobManage, Permission::RefundIssue);
    }

    /** PV-55: a registrar's circuit breaker has just opened; at most once per registrar per UTC day. */
    public function registrarUnavailable(string $registrar, int $seconds): void
    {
        try {
            if (preg_match('/^[a-z0-9_-]{1,32}$/', $registrar) !== 1 || $seconds < 1) {
                throw new \InvalidArgumentException('Registrar alerts take a registrar code and a duration.');
            }
            $now = $this->utcNow();
            if (!$this->claim(self::REGISTRAR, $registrar, $now)) {
                return;
            }
            $sent = $this->send([Permission::ProvisioningJobManage], EmailTemplates::REGISTRAR_UNAVAILABLE, [
                'registrar' => $registrar,
                'minutes' => (string) max(1, intdiv($seconds + 59, 60)),
                'time' => $now->format(self::TIME_FORMAT),
            ]);
            $this->record(['alert' => self::REGISTRAR, 'registrar' => $registrar, 'open_seconds' => $seconds, 'members' => $sent]);
        } catch (\Throwable $e) {
            $this->logger->error('provisioning.staff_alert_failed', ['alert' => self::REGISTRAR, 'registrar' => $registrar, 'error' => $e::class]);
        }
    }

    /** PV-319: a registration has just moved away from a registrar that is down; at most once per registrar per UTC day. */
    public function registrarFailover(string $from, string $to): void
    {
        try {
            if (preg_match('/^[a-z0-9_-]{1,32}$/', $from) !== 1 || preg_match('/^[a-z0-9_-]{1,32}$/', $to) !== 1) {
                throw new \InvalidArgumentException('Failover alerts take two registrar codes.');
            }
            $now = $this->utcNow();
            if (!$this->claim(self::FAILOVER, $from, $now)) {
                return;
            }
            $sent = $this->send([Permission::ProvisioningJobManage], EmailTemplates::REGISTRAR_FAILOVER, [
                'from' => $from,
                'to' => $to,
                'time' => $now->format(self::TIME_FORMAT),
            ]);
            $this->record(['alert' => self::FAILOVER, 'from' => $from, 'to' => $to, 'members' => $sent]);
        } catch (\Throwable $e) {
            $this->logger->error('provisioning.staff_alert_failed', ['alert' => self::FAILOVER, 'registrar' => $from, 'error' => $e::class]);
        }
    }

    /**
     * PV-306, PV-307: the daily sync found a domain gone at its registrar ($registryExpiry null),
     * or a different expiry there. Once per domain and finding per UTC day, under the hourly cap.
     */
    public function domainRegistryFinding(string $domainId, string $domain, string $registrar, \DateTimeImmutable $ourExpiry, ?\DateTimeImmutable $registryExpiry): void
    {
        $type = $registryExpiry === null ? self::REGISTRY_GONE : self::REGISTRY_DIFFERS;
        try {
            if (preg_match('/^[a-f0-9]{32}$/', $domainId) !== 1 || preg_match('/^[a-z0-9_-]{1,32}$/', $registrar) !== 1) {
                throw new \InvalidArgumentException('Domain alerts take a domain ID and a registrar code.');
            }
            $now = $this->utcNow();
            if (!$this->claim($type, $domainId, $now)) {
                return;
            }
            $parameters = ['domain' => $domain, 'registrar' => $registrar];
            if ($registryExpiry !== null) {
                $parameters['ours'] = $ourExpiry->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
                $parameters['registry'] = $registryExpiry->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
            }
            $sent = $this->send([Permission::ProvisioningJobManage], $registryExpiry === null ? EmailTemplates::DOMAIN_NOT_AT_REGISTRAR : EmailTemplates::DOMAIN_EXPIRY_DIFFERS, $parameters);
            $this->record(['alert' => $type, 'domain' => $domainId, 'registrar' => $registrar, 'members' => $sent]);
        } catch (\Throwable $e) {
            $this->logger->error('provisioning.staff_alert_failed', ['alert' => $type, 'error' => $e::class]);
        }
    }

    /** THREAT-MODEL-EXISTING-DOMAINS.md ED-27: a registrar renewed a domain and no paid renewal here explains it. */
    public function renewedWithoutPayment(string $renewalId, string $domain, string $registrar, \DateTimeImmutable $before, \DateTimeImmutable $expiry): void
    {
        try {
            if (preg_match('/^[a-f0-9]{32}$/', $renewalId) !== 1 || preg_match('/^[a-z0-9_-]{1,32}$/', $registrar) !== 1) {
                throw new \InvalidArgumentException('Renewal alerts take a renewal ID and a registrar code.');
            }
            if (!$this->claim(self::RENEWED_UNPAID, $renewalId, $this->utcNow())) {
                return;
            }
            $utc = new \DateTimeZone('UTC');
            $sent = $this->send([Permission::ProvisioningJobManage], EmailTemplates::DOMAIN_RENEWED_UNPAID, [
                'domain' => $domain, 'registrar' => $registrar, 'ours' => $before->setTimezone($utc)->format('Y-m-d'), 'registry' => $expiry->setTimezone($utc)->format('Y-m-d'),
            ]);
            $this->record(['alert' => self::RENEWED_UNPAID, 'renewal' => $renewalId, 'registrar' => $registrar, 'members' => $sent]);
        } catch (\Throwable $e) {
            $this->logger->error('provisioning.staff_alert_failed', ['alert' => self::RENEWED_UNPAID, 'error' => $e::class]);
        }
    }

    /**
     * PV-45: once per UTC day from 07:00, if any job waits for staff.
     *
     * @return bool whether a summary was sent by this call
     */
    public function dailySummary(): bool
    {
        try {
            $now = $this->utcNow();
            $day = $now->format('Ymd');
            if ((int) $now->format('G') < self::SUMMARY_HOUR_UTC || $this->summaryDay === $day) {
                return false;
            }
            $claimed = $this->redis->setIfAbsentEx(self::KEY_PREFIX . 'summary:' . $day, self::CLAIM_SECONDS, '1');
            // Claimed here or by another worker: either way today's summary is handled.
            $this->summaryDay = $day;
            if (!$claimed) {
                return false;
            }
            $waiting = $this->store->waitingJobs();
            if ($waiting->nothing()) {
                return false;
            }
            $sent = $this->send([Permission::ProvisioningJobManage], EmailTemplates::ORDER_JOBS_WAITING, [
                'waiting' => (string) $waiting->count,
                'uncertain' => (string) $waiting->uncertain,
                'since' => $waiting->oldestSince?->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT) ?? '',
                'held' => (string) $waiting->held,
                'unread' => (string) $waiting->unread,
                'flagged' => (string) $waiting->flagged,
                'stale_zones' => (string) $waiting->staleZones,
            ]);
            $this->record(['alert' => 'summary', 'waiting' => $waiting->count, 'uncertain_jobs' => $waiting->uncertain, 'held_orders' => $waiting->held, 'unread_domains' => $waiting->unread, 'flagged_records' => $waiting->flagged, 'stale_zones' => $waiting->staleZones, 'members' => $sent]);

            return $sent > 0;
        } catch (\Throwable $e) {
            $this->logger->error('provisioning.staff_alert_failed', ['alert' => 'summary', 'error' => $e::class]);

            return false;
        }
    }

    private function alert(string $type, string $orderId, string $code, bool $uncertain, ?JobKind $kind, Permission ...$permissions): void
    {
        try {
            if (preg_match(self::CODE, $code) !== 1) {
                throw new \InvalidArgumentException('Alert codes are fixed lowercase codes.');
            }
            $now = $this->utcNow();
            if (!$this->claim($type, $orderId, $now)) {
                return;
            }
            $number = $this->store->orderNumber($orderId) ?? throw new \UnexpectedValueException('Order not found.');
            $sent = $this->send(array_values($permissions), EmailTemplates::ORDER_NEEDS_STAFF, [
                'alert' => $type,
                'order' => $number,
                'kind' => $kind === null ? '' : $kind->value,
                'code' => $code,
                'uncertain' => $uncertain ? '1' : '0',
                'time' => $now->format(self::TIME_FORMAT),
            ]);
            $this->record(['alert' => $type, 'order' => $orderId, 'code' => $code, 'uncertain' => $uncertain, 'members' => $sent]);
        } catch (\Throwable $e) {
            $this->logger->error('provisioning.staff_alert_failed', ['alert' => $type, 'order' => $orderId, 'error' => $e::class]);
        }
    }

    /** PV-44: one alert per subject and type per UTC day, then at most HOURLY_CAP an hour in all. */
    private function claim(string $type, string $subject, \DateTimeImmutable $now): bool
    {
        if (!$this->redis->setIfAbsentEx(self::KEY_PREFIX . $type . ':' . $subject . ':' . $now->format('Ymd'), self::CLAIM_SECONDS, '1')) {
            return false;
        }
        if ($this->limiter->hit('provisioning-staff-alerts', self::HOURLY_CAP, 3600) !== 0) {
            $this->logger->warning('provisioning.staff_alert_suppressed', ['alert' => $type, 'subject' => $subject]);

            return false;
        }

        return true;
    }

    /**
     * PV-42, PV-68: active holders of a role with any of the permissions, plus the staff managers.
     *
     * @param list<Permission> $permissions
     * @param array<string, string> $parameters
     */
    private function send(array $permissions, string $template, array $parameters): int
    {
        $wanted = [...$permissions, Permission::StaffManage];
        $roles = array_values(array_filter(
            StaffRole::cases(),
            static fn (StaffRole $r): bool => array_filter($wanted, static fn (Permission $p): bool => in_array($p, $r->permissions(), true)) !== [],
        ));
        $sent = 0;
        foreach ($this->staff->activeHoldersOf($roles) as $member) {
            try {
                $this->outbox->enqueue(new EmailAddress($member['email']), $template, ['name' => $member['full_name']] + $parameters);
                ++$sent;
            } catch (\Throwable $e) {
                $this->logger->error('provisioning.staff_alert_failed', ['template' => $template, 'error' => $e::class]);
            }
        }

        return $sent;
    }

    /**
     * PV-47: log and audit, codes and counts only.
     *
     * @param array<string, string|int|bool> $details
     */
    private function record(array $details): void
    {
        $this->logger->info('provisioning.staff_alert', $details);
        $this->audit->record(AuditEventType::PROVISIONING_STAFF_ALERT, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), details: $details);
    }

    private function utcNow(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
    }
}
