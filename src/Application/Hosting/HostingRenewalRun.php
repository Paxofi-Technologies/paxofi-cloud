<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\ExclusiveLock;
use PaxofiCloud\Application\Contracts\HostingRenewalStore;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Domain\Hosting\RenewalReminder;

/**
 * Renewal invoices and reminders (THREAT-MODEL-HOSTING.md HO-44, HO-45,
 * HO-49), and terms refunded before they started (HO-57). It places orders
 * and queues emails; it charges nobody and never contacts a hosting server.
 */
final class HostingRenewalRun
{
    public const int INTERVAL_SECONDS = 900;
    private const int BATCH = 50;
    /** Nothing in the first hour of the day, in Lagos. */
    private const int FROM_HOUR = 1;
    private const string TIMEZONE = 'Africa/Lagos';

    private ?\DateTimeImmutable $lastRun = null;
    /** @var array<string, string> service ID => the day it could not be invoiced, so it cannot crowd out others */
    private array $stuck = [];

    /** @param \Closure(string, string): void $alert tells staff: the order that sold the hosting, a fixed code */
    public function __construct(
        private readonly HostingRenewalStore $renewals,
        private readonly HostingRenewalInvoices $invoices,
        private readonly ExclusiveLock $lock,
        private readonly EmailOutbox $outbox,
        private readonly AuditTrail $audit,
        private readonly Clock $clock,
        private readonly \Closure $alert,
        private readonly ?Logger $logger = null,
    ) {
    }

    /** @return int invoices made and reminders recorded in this pass */
    public function runOnce(): int
    {
        $now = $this->clock->now();
        $local = $now->setTimezone(new \DateTimeZone(self::TIMEZONE));
        if ((int) $local->format('G') < self::FROM_HOUR || ($this->lastRun !== null && $now < $this->lastRun->modify('+' . self::INTERVAL_SECONDS . ' seconds'))) {
            return 0;
        }
        $this->lastRun = $now;
        $day = $local->format('Y-m-d');
        $this->stuck = array_filter($this->stuck, static fn (string $on): bool => $on === $day);

        foreach ($this->renewals->takeBackRefunded() as $renewal) {
            $this->audit->record(AuditEventType::HOSTING_RENEWAL_TAKEN_BACK, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $renewal->accountId, details: [
                'service' => $renewal->serviceId, 'order_id' => (string) $renewal->orderId, 'until' => $renewal->termStart->format('Y-m-d'),
            ]);
        }
        $done = 0;
        foreach ($this->renewals->due($now, self::BATCH + count($this->stuck)) as $due) {
            $id = $due->term->service->id;
            if (isset($this->stuck[$id])) {
                continue;
            }
            try {
                $problem = $this->invoiceLocked($id, $now);
            } catch (\Throwable $e) {
                // Every step can be repeated: the next pass takes it up where it stopped.
                $this->logger?->error('hosting.renewal_failed', ['service' => $id, 'error' => $e::class]);
                $problem = null;
                $this->stuck[$id] = $day;
            }
            if ($problem !== null) {
                $this->stuck[$id] = $day;
                ($this->alert)($due->term->service->orderId, $problem);
            } elseif (!isset($this->stuck[$id])) {
                $done++;
            }
        }
        foreach ($this->renewals->toRemind($now, self::BATCH) as $unpaid) {
            $stage = RenewalReminder::dueStage($unpaid->paidUntil, $now, $unpaid->extraDays);
            if ($stage !== null && $this->renewals->reminded($unpaid->renewalId, $stage, $now, $this->email($unpaid, $stage))) {
                $done++;
            }
        }

        return $done;
    }

    /** HO-48: under the lock of a plan change, so a change confirmed at the same moment is never invoiced at the old plan's price. */
    private function invoiceLocked(string $serviceId, \DateTimeImmutable $now): ?string
    {
        $lock = HostingPlanChanges::LOCK . $serviceId;
        if (!$this->lock->acquire($lock)) {
            return null;
        }
        try {
            $due = $this->renewals->due($now, 1, $serviceId)[0] ?? null;

            return $due === null ? null : $this->invoice($due, $now);
        } finally {
            $this->lock->release($lock);
        }
    }

    /** @return string|null why there is no invoice */
    private function invoice(HostingRenewalDue $due, \DateTimeImmutable $now): ?string
    {
        $term = $due->term;
        $service = $term->service;
        $quote = $this->invoices->quote($term, $now);
        if (is_string($quote)) {
            return $quote;
        }
        if ($due->identityId === null) {
            return 'no_account_owner';
        }
        $renewalId = $due->renewalId ?? $this->renewals->reserve($service->id, $term->paidUntil, $now);
        if ($renewalId === null) {
            return null;
        }
        $this->invoices->place($term, $quote, $renewalId, $due->identityId, $now, $term->paidUntil->modify('+' . RenewalReminder::END_DAYS . ' days'), max($now, $term->paidUntil), ClientContext::ip('0.0.0.0'));

        return null;
    }

    /** @return (\Closure(): void)|null null when there is no owner to write to */
    private function email(UnpaidHostingRenewal $r, string $stage): ?\Closure
    {
        try {
            $to = new EmailAddress((string) $r->ownerEmail);
        } catch (\InvalidArgumentException) {
            $this->logger?->warning('hosting.renewal_no_recipient', ['renewal' => $r->renewalId, 'stage' => $stage]);

            return null;
        }

        return function () use ($to, $r, $stage): void {
            $this->outbox->enqueue($to, EmailTemplates::HOSTING_RENEWAL, [
                'name' => $r->ownerName,
                'stage' => $stage,
                'domain' => $r->domain,
                'plan' => $r->planName,
                'invoice' => $r->invoiceNumber,
                'total_minor' => (string) $r->totalMinor,
                'price_minor' => (string) $r->priceMinor,
                'last_price_minor' => (string) $r->lastPriceMinor,
                'currency' => $r->currency->value,
                'paid_until' => $r->paidUntil->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                'extra_days' => (string) $r->extraDays,
                'from_credit' => $r->fromCredit ? '1' : '0',
            ]);
        };
    }
}
