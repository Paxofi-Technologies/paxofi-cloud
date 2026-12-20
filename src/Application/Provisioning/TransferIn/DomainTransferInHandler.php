<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\TransferIn;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DomainCostStore;
use PaxofiCloud\Application\Contracts\FxRateStore;
use PaxofiCloud\Application\Provisioning\ClaimedJob;
use PaxofiCloud\Application\Provisioning\ProvisioningHandler;
use PaxofiCloud\Application\Provisioning\Registration\DomainNames;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Domain\Pricing\Decimal;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * Transfers in the domain of one paid transfer line
 * (THREAT-MODEL-PROVISIONING.md §4.32, PV-265 to PV-267). Before the transfer
 * is sent: the line must agree with its order, an uncertain job only reads
 * the status (never sends twice), then the period, the loss guard on the
 * registrar's transfer cost and the sealed code, then the one transfer call.
 * After it is sent the job waits at the registrar, reading the status every
 * 6 hours for up to 7 days: completed is recorded in `domains`, rejected is
 * refunded, and anything else ends with staff. The code is purged as soon as
 * it is no longer needed (PV-262).
 */
final readonly class DomainTransferInHandler implements ProvisioningHandler
{
    /** PV-266, DOM-010: the status is read every 6 hours. */
    public const int POLL_SECONDS = JobOutcome::MAX_WAIT_SECONDS;
    /** PV-266, DOM-010: a transfer still pending this long after it was sent goes to staff. */
    public const int TIMEOUT_DAYS = 7;
    public const int YEARS = 1;

    /** @var array<string, DomainTransferrer> provider => adapter */
    private array $transferrers;

    /**
     * @param list<DomainTransferrer> $transferrers
     * @param array<string, string> $costEnvironments provider => cost snapshot environment
     */
    public function __construct(
        private TransferInStore $store,
        array $transferrers,
        private TransferCodeOpener $codes,
        private DomainCostStore $costs,
        private array $costEnvironments,
        private FxRateStore $rates,
        private AuditTrail $audit,
        private Clock $clock,
    ) {
        $byProvider = [];
        foreach ($transferrers as $transferrer) {
            $byProvider[$transferrer->provider()] = $transferrer;
        }
        $this->transferrers = $byProvider;
    }

    public function kind(): JobKind
    {
        return JobKind::DomainTransferIn;
    }

    public function run(ClaimedJob $job): JobOutcome
    {
        $transfer = $this->store->line($job->orderId, $job->lineNo);
        if ($transfer === null || !DomainNames::isValid($transfer->domain())) {
            return JobOutcome::needsStaff('line_missing');
        }
        if ($transfer->recorded) {
            // PV-267: a crash after the record and before the outcome.
            return JobOutcome::succeeded();
        }
        $transferrer = $this->transferrers[$transfer->registrar()] ?? null;
        if ($transferrer === null) {
            return JobOutcome::needsStaff('registrar_unsupported');
        }
        if ($transfer->sentAt !== null) {
            return $this->waitOrFinish($transfer, $transferrer, $transfer->sentAt);
        }
        if ($job->uncertain) {
            // PV-265: the last attempt may have reached the registrar; ask, never send again.
            return $this->confirmSent($transfer, $transferrer);
        }

        return $this->send($job, $transfer, $transferrer);
    }

    private function send(ClaimedJob $job, TransferInLine $transfer, DomainTransferrer $transferrer): JobOutcome
    {
        if ($transfer->line->years !== self::YEARS) {
            return JobOutcome::needsStaff('period_unsupported');
        }
        // PV-28: a member approved this job's price; every other check still ran.
        $hold = $job->lossApproved ? null : $this->lossGuard($transfer);
        if ($hold !== null) {
            return $hold;
        }
        if ($transfer->sealedAuthCode === null) {
            return $this->needsStaff($transfer, 'auth_code_missing');
        }
        $code = $this->codes->open($transfer->sealedAuthCode, $transfer->domain());
        if ($code === null) {
            return $this->needsStaff($transfer, 'auth_code_invalid');
        }
        $registrant = Registrant::from($transfer->line);
        if ($registrant === null) {
            return $this->needsStaff($transfer, 'registrant_invalid');
        }
        $outcome = $transferrer->transfer(new TransferInRequest($transfer->domain(), $code, self::YEARS, $transfer->line->privacy, $registrant));

        return match ($outcome->result) {
            JobOutcome::SUCCEEDED => $this->sent($transfer),
            JobOutcome::FAILED => $this->rejected($transfer, $outcome->code ?? 'transfer_rejected'),
            JobOutcome::NEEDS_STAFF => $this->needsStaff($transfer, $outcome->code ?? 'needs_staff'),
            default => $outcome,
        };
    }

    /** PV-265: after an attempt that may have reached the registrar, only the status decides. */
    private function confirmSent(TransferInLine $transfer, DomainTransferrer $transferrer): JobOutcome
    {
        $status = $transferrer->transferStatus($transfer->domain());

        return match ($status->state) {
            TransferInStatus::PENDING, TransferInStatus::COMPLETED => $this->sentThenFinish($transfer, $transferrer, $status),
            // The registrar has no transfer: stay uncertain; after the last attempt staff decide (PV-7).
            TransferInStatus::NOT_FOUND => JobOutcome::retryUncertain('transfer_unconfirmed'),
            TransferInStatus::REJECTED => $this->rejected($transfer, 'transfer_rejected'),
            default => self::uncertain($status->problem),
        };
    }

    private function sentThenFinish(TransferInLine $transfer, DomainTransferrer $transferrer, TransferInStatus $status): JobOutcome
    {
        $now = $this->clock->now();
        $this->store->markSent($transfer->orderId(), $transfer->lineNo(), $now);
        $this->audited(AuditEventType::DOMAIN_TRANSFER_IN_SENT, AuditEvent::SUCCESS, $transfer, []);

        return $status->state === TransferInStatus::COMPLETED ? $this->completed($transfer, $transferrer, $status) : JobOutcome::waiting('transfer_pending', self::POLL_SECONDS);
    }

    private function sent(TransferInLine $transfer): JobOutcome
    {
        $this->store->markSent($transfer->orderId(), $transfer->lineNo(), $this->clock->now());
        $this->audited(AuditEventType::DOMAIN_TRANSFER_IN_SENT, AuditEvent::SUCCESS, $transfer, []);

        return JobOutcome::waiting('transfer_pending', self::POLL_SECONDS);
    }

    /** PV-266: read the status once; record, refund, wait again or hand to staff. */
    private function waitOrFinish(TransferInLine $transfer, DomainTransferrer $transferrer, \DateTimeImmutable $sentAt): JobOutcome
    {
        $status = $transferrer->transferStatus($transfer->domain());
        if ($status->state === TransferInStatus::COMPLETED) {
            return $this->completed($transfer, $transferrer, $status);
        }
        if ($status->state === TransferInStatus::REJECTED) {
            return $this->rejected($transfer, 'transfer_rejected');
        }
        if ($status->state === TransferInStatus::NOT_FOUND) {
            return $this->needsStaff($transfer, 'transfer_lost');
        }
        if ($this->clock->now() >= $sentAt->modify('+' . self::TIMEOUT_DAYS . ' days')) {
            return $this->needsStaff($transfer, 'transfer_timeout');
        }
        if ($status->state === TransferInStatus::PENDING) {
            return JobOutcome::waiting('transfer_pending', self::POLL_SECONDS);
        }
        // The status could not be read. The transfer was sent, so running out of attempts must reach staff, never a
        // refund (the domain may still arrive): every retry here is uncertain (PV-7). A pending read clears it again.
        $problem = $status->problem ?? JobOutcome::retry('reply_unreadable');

        return match ($problem->result) {
            JobOutcome::NEEDS_STAFF, JobOutcome::FAILED => $this->needsStaff($transfer, $problem->code ?? 'needs_staff'),
            JobOutcome::RETRY => JobOutcome::retryUncertain($problem->code ?? 'reply_unreadable'),
            // Deferred by the circuit breaker: nothing was asked.
            default => $problem,
        };
    }

    private function completed(TransferInLine $transfer, DomainTransferrer $transferrer, TransferInStatus $status): JobOutcome
    {
        $now = $this->clock->now();
        if ($status->expiresAt === null || $status->expiresAt <= $now) {
            // PV-267: never record a domain without a readable expiry from the registrar.
            return JobOutcome::retryUncertain('transfer_expiry_unknown');
        }
        // PV-301: the privacy the customer ordered is set before the domain is recorded, so it is never recorded without it.
        $privacy = $transferrer->applyPrivacy($transfer->domain(), $transfer->line->privacy);
        if ($privacy !== null && $privacy->result !== JobOutcome::SUCCEEDED) {
            return match ($privacy->result) {
                // The domain is ours: running out of attempts must reach staff, never a refund (PV-7).
                JobOutcome::RETRY => JobOutcome::retryUncertain('privacy_pending'),
                JobOutcome::DEFERRED, JobOutcome::WAITING => $privacy,
                default => $this->needsStaff($transfer, 'privacy_not_applied'),
            };
        }
        $id = bin2hex(random_bytes(16));
        $this->store->record(new TransferredDomain(
            $id,
            $transfer->line->accountId,
            $transfer->orderId(),
            $transfer->lineNo(),
            $transfer->domain(),
            $transfer->registrar(),
            $transferrer->simulated(),
            $now,
            $status->expiresAt,
        ));
        $this->audited(AuditEventType::DOMAIN_TRANSFER_IN_COMPLETED, AuditEvent::SUCCESS, $transfer, ['domain_id' => $id]);

        return JobOutcome::succeeded();
    }

    /** PV-265, PV-266: nothing was transferred, so the line is refunded (section 4.3); the code is no longer needed. */
    private function rejected(TransferInLine $transfer, string $code): JobOutcome
    {
        $this->store->purgeCode($transfer->orderId(), $transfer->lineNo(), $this->clock->now());
        $this->audited(AuditEventType::DOMAIN_TRANSFER_IN_REJECTED, AuditEvent::FAILURE, $transfer, ['code' => $code]);

        return JobOutcome::failed($code);
    }

    private function needsStaff(TransferInLine $transfer, string $code): JobOutcome
    {
        // PV-262: after a timeout or a lost transfer the code is purged; staff never need it (PV-272).
        if (in_array($code, ['transfer_timeout', 'transfer_lost', 'auth_code_invalid'], true)) {
            $this->store->purgeCode($transfer->orderId(), $transfer->lineNo(), $this->clock->now());
        }
        $this->audited(AuditEventType::DOMAIN_TRANSFER_IN_NEEDS_STAFF, AuditEvent::FAILURE, $transfer, ['code' => $code]);

        return JobOutcome::needsStaff($code);
    }

    private static function uncertain(?JobOutcome $problem): JobOutcome
    {
        if ($problem === null || $problem->result === JobOutcome::RETRY) {
            return JobOutcome::retryUncertain($problem->code ?? 'transfer_unconfirmed');
        }

        return $problem;
    }

    /** PV-265 (PV-19, DX-7): the registrar's current transfer cost, in the order currency, must not exceed the price paid before tax. */
    private function lossGuard(TransferInLine $transfer): ?JobOutcome
    {
        $registrar = $transfer->registrar();
        $tld = DomainNames::extension($transfer->domain());
        $cost = (($this->costs->latestAccepted($registrar, $this->costEnvironments[$registrar] ?? 'live') ?? [])[$tld] ?? null)?->transfer;
        $rates = $this->rates->latestAccepted();
        if ($cost === null || $rates === null) {
            $this->hold($transfer, $tld, null);

            return JobOutcome::needsStaff('cost_unknown');
        }
        try {
            $converted = Decimal::ceilToInt($rates->rates->convert($cost->minor, $cost->currency, $transfer->currency()));
        } catch (\Throwable) {
            $this->hold($transfer, $tld, null);

            return JobOutcome::needsStaff('cost_unknown');
        }
        if ($converted > $transfer->line->priceMinor) {
            $this->hold($transfer, $tld, $converted);

            return JobOutcome::needsStaff('loss_hold');
        }

        return null;
    }

    private function hold(TransferInLine $transfer, string $tld, ?int $costMinor): void
    {
        $details = [
            'order_id' => $transfer->orderId(),
            'line_no' => $transfer->lineNo(),
            'registrar' => $transfer->registrar(),
            'extension' => $tld,
            'currency' => strtolower($transfer->currency()->value),
            'price_minor' => $transfer->line->priceMinor,
        ];
        if ($costMinor !== null) {
            $details['cost_minor'] = $costMinor;
        }
        $this->audit->record(AuditEventType::PROVISIONING_LOSS_HOLD, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $transfer->line->accountId, details: $details);
    }

    /**
     * PV-271: ids and fixed codes only; never the domain name, the code or contact data.
     *
     * @param array<string, bool|int|string> $details
     */
    private function audited(string $type, string $outcome, TransferInLine $transfer, array $details): void
    {
        $this->audit->record($type, $outcome, ClientContext::ip('0.0.0.0'), accountId: $transfer->line->accountId, details: [
            'order_id' => $transfer->orderId(),
            'line_no' => $transfer->lineNo(),
        ] + $details);
    }
}
