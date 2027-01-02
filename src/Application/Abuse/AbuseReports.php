<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Abuse;

use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Identity\Challenge\ChallengeGate;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;

/** The public form (THREAT-MODEL-ABUSE-REPORTS.md AB-1 to AB-5). */
final readonly class AbuseReports
{
    public const int PER_VISITOR_HOUR = 5;
    public const int PER_EMAIL_DAY = 10;

    public function __construct(
        private AbuseReportStore $store,
        private AbuseEmails $emails,
        private SwitchReader $switches,
        private ChallengeGate $challenge,
        private TransactionManager $transactions,
        private RateLimiter $limiter,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    public function open(): bool
    {
        return $this->switches->isOn(OperatingSwitch::AbuseForm);
    }

    /**
     * @param array<array-key, mixed> $data kind, address, details, name, email, and the challenge token
     * @return string the reference; the same whether or not the address is ours (AB-4)
     * @throws AbuseReportRefused|\PaxofiCloud\Application\Identity\Challenge\ChallengeRequired|\PaxofiCloud\Application\Identity\Challenge\ChallengeUnavailable
     */
    public function report(array $data, ClientContext $client): string
    {
        if (!$this->open()) {
            throw new AbuseReportRefused(AbuseReportRefused::CLOSED);
        }
        [$said, $errors] = AbuseReportText::read($data);
        if ($said === null) {
            throw new AbuseReportRefused(AbuseReportRefused::INVALID, $errors);
        }
        $retry = max(
            $this->limiter->hit('abuse:ip:' . hash('sha256', $client->ip), self::PER_VISITOR_HOUR, 3600),
            $this->limiter->hit('abuse:email:' . (new EmailAddress($said['email']))->hash(), self::PER_EMAIL_DAY, 86400),
        );
        if ($retry > 0) {
            throw new AbuseReportRefused(AbuseReportRefused::TOO_MANY, retryAfter: $retry);
        }
        $this->challenge->assertHuman(ChallengeGate::token($data), ChallengeGate::ABUSE_REPORT, $client->ip);

        $report = AbuseReport::received($said, null, $this->clock->now());
        $this->transactions->transaction(function () use ($report): void {
            $this->store->add($report);
            $this->emails->receipt($report);
            $this->emails->arrived($report);
        });
        $this->audit->record(AuditEventType::ABUSE_REPORT_RECEIVED, AuditEvent::SUCCESS, $client, details: ['report' => $report->id, 'kind' => $report->kind->value]);

        return $report->reference;
    }
}
