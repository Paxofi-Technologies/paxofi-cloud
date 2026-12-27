<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\ProvisioningNoticeStore;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Domain\Provisioning\JobKind;

/**
 * Tells the account owner that a new domain is registered or new hosting is
 * ready (THREAT-MODEL-TRANSACTIONAL-EMAIL.md E-19). Called by the worker only
 * after it has committed the job's success. Best effort: a failure is logged
 * and never changes the job.
 */
final readonly class ProvisioningCustomerNotices
{
    public function __construct(
        private ProvisioningNoticeStore $store,
        private EmailOutbox $outbox,
        private Logger $logger,
    ) {
    }

    public function succeeded(ClaimedJob $job): void
    {
        if ($job->kind !== JobKind::DomainRegister && $job->kind !== JobKind::HostingCreate) {
            return;
        }
        $context = ['order' => $job->orderId, 'line' => $job->lineNo, 'kind' => $job->kind->value];
        try {
            [$template, $details, $own] = $job->kind === JobKind::DomainRegister
                ? $this->domain($job)
                : $this->hosting($job);
            if ($details === null || $details['owner_email'] === null) {
                $this->logger->warning('provisioning.customer_notice_no_owner', $context);

                return;
            }
            $this->outbox->enqueue(new EmailAddress($details['owner_email']), $template, ['name' => $details['owner_name'], 'domain' => $details['domain']] + $own);
        } catch (\Throwable $e) {
            $this->logger->error('provisioning.customer_notice_failed', $context + ['error' => $e::class]);
        }
    }

    /** @return array{string, array{domain: string, owner_email: ?string, owner_name: string, ...}|null, array<string, string>} */
    private function domain(ClaimedJob $job): array
    {
        $details = $this->store->domain($job->orderId, $job->lineNo);

        return [EmailTemplates::DOMAIN_REGISTERED, $details, $details === null ? [] : ['expires_at' => self::utc($details['until'])]];
    }

    /** @return array{string, array{domain: string, owner_email: ?string, owner_name: string, ...}|null, array<string, string>} */
    private function hosting(ClaimedJob $job): array
    {
        $details = $this->store->hosting($job->orderId, $job->lineNo);

        return [EmailTemplates::HOSTING_READY, $details, $details === null ? [] : ['plan' => $details['plan'], 'paid_until' => self::utc($details['until'])]];
    }

    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
