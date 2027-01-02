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
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Support\SupportText;
use PaxofiCloud\Domain\Abuse\AbuseResult;
use PaxofiCloud\Domain\Abuse\AbuseState;
use PaxofiCloud\Domain\Staff\Permission;

/** The staff side of abuse reports (THREAT-MODEL-ABUSE-REPORTS.md AB-6 to AB-13). Every method checks `service.suspend.abuse` again; none changes a service (AB-7). */
final readonly class StaffAbuseReports
{
    public const int WRITES_PER_HOUR = 120;
    public const int PER_PAGE = 25;

    public function __construct(
        private AbuseReportStore $store,
        private AbuseEmails $emails,
        private StaffAuthorizer $authorizer,
        private TransactionManager $transactions,
        private RateLimiter $limiter,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @param array<array-key, mixed> $query state, search, page
     * @return array<string, mixed>
     * @throws AbuseCaseRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function list(string $staffId, ClientContext $client, array $query): array
    {
        $this->authorizer->authorize($staffId, Permission::ServiceSuspendAbuse, $client);
        $state = AbuseState::tryFrom(self::text($query, 'state') ?? AbuseState::Open->value);
        $page = self::text($query, 'page') ?? '1';
        $search = self::text($query, 'search');
        if ($state === null || preg_match('/^[1-9][0-9]{0,3}$/D', $page) !== 1 || strlen($search ?? '') > 253) {
            throw new AbuseCaseRefused(AbuseCaseRefused::INVALID);
        }
        $now = $this->clock->now();
        $found = $this->store->search($state, $search, self::PER_PAGE + 1, ((int) $page - 1) * self::PER_PAGE);

        return [
            'reports' => array_map(static fn (AbuseReport $r): array => self::summary($r, $now), array_slice($found, 0, self::PER_PAGE)),
            'more' => count($found) > self::PER_PAGE,
            'counts' => $this->store->counts($now),
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws AbuseCaseRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function detail(string $staffId, ClientContext $client, mixed $id, bool $opened = true): array
    {
        $this->authorizer->authorize($staffId, Permission::ServiceSuspendAbuse, $client);
        $report = $this->store->find(self::id($id)) ?? throw new AbuseCaseRefused(AbuseCaseRefused::NOT_FOUND);
        if ($opened) {
            $this->record(AuditEventType::ABUSE_REPORT_VIEWED, $client, $staffId, $report);
        }
        $names = $this->store->staffNames(array_values(array_filter([$report->enteredBy, $report->takenBy, $report->closedBy])));
        $name = static fn (?string $member): ?string => $member === null ? null : ($names[$member] ?? '');

        return [
            'report' => self::summary($report, $this->clock->now()) + [
                'details' => $report->details,
                'reporter' => ['name' => $report->reporterName, 'email' => $report->reporterEmail],
                'entered_by' => $name($report->enteredBy),
                'taken_by' => $name($report->takenBy),
                'taken_at' => self::time($report->takenAt),
                'closed_by' => $name($report->closedBy),
                'closed_at' => self::time($report->closedAt),
                'result' => $report->result?->value,
                'note' => $report->note,
            ],
            'ours' => $report->host === null ? [] : $this->store->ours(ReportedAddress::namesAbove($report->host)),
        ];
    }

    /**
     * AB-13: one that came by email. The reporter gets no receipt.
     *
     * @param array<array-key, mixed> $input kind, address, details, name, email
     * @return string its ID
     * @throws AbuseCaseRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function enter(string $staffId, ClientContext $client, array $input): string
    {
        $this->allowed($staffId, $client);
        [$said, $errors] = AbuseReportText::read($input);
        if ($said === null) {
            throw new AbuseCaseRefused(AbuseCaseRefused::INVALID, $errors);
        }
        $report = AbuseReport::received($said, $staffId, $this->clock->now());
        $this->transactions->transaction(function () use ($report): void {
            $this->store->add($report);
            $this->emails->arrived($report);
        });
        $this->record(AuditEventType::ABUSE_REPORT_RECEIVED, $client, $staffId, $report, ['kind' => $report->kind->value]);

        return $report->id;
    }

    /** @throws AbuseCaseRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied */
    public function take(string $staffId, ClientContext $client, mixed $id): void
    {
        $this->allowed($staffId, $client);
        $report = $this->change($id, static fn (AbuseReport $report, \DateTimeImmutable $now): AbuseReport => $report->taken($staffId, $now));
        $this->record(AuditEventType::ABUSE_REPORT_TAKEN, $client, $staffId, $report);
    }

    /**
     * @param array<array-key, mixed> $input id, result, note
     * @throws AbuseCaseRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function close(string $staffId, ClientContext $client, array $input): void
    {
        $this->allowed($staffId, $client);
        $result = is_string($input['result'] ?? null) ? AbuseResult::tryFrom($input['result']) : null;
        [$note, $problem] = SupportText::message($input['note'] ?? null);
        if ($result === null || $note === null) {
            throw new AbuseCaseRefused(AbuseCaseRefused::INVALID, array_filter(['result' => $result === null ? SupportText::REQUIRED : null, 'note' => $problem]));
        }
        $report = $this->change($input['id'] ?? null, static fn (AbuseReport $report, \DateTimeImmutable $now): AbuseReport => $report->closed($staffId, $result, $note, $now));
        $this->record(AuditEventType::ABUSE_REPORT_CLOSED, $client, $staffId, $report, ['result' => $result->value]);
    }

    /** @param \Closure(AbuseReport, \DateTimeImmutable): AbuseReport $change */
    private function change(mixed $id, \Closure $change): AbuseReport
    {
        $id = self::id($id);

        /** @var AbuseReport */
        return $this->transactions->transaction(function () use ($id, $change): AbuseReport {
            $report = $this->store->lock($id) ?? throw new AbuseCaseRefused(AbuseCaseRefused::NOT_FOUND);
            if ($report->state === AbuseState::Closed) {
                throw new AbuseCaseRefused(AbuseCaseRefused::ALREADY_CLOSED);
            }
            $next = $change($report, $this->clock->now());
            $this->store->save($next);

            return $next;
        });
    }

    private function allowed(string $staffId, ClientContext $client): void
    {
        $this->authorizer->authorize($staffId, Permission::ServiceSuspendAbuse, $client);
        $retry = $this->limiter->hit('staff:abuse:' . $staffId, self::WRITES_PER_HOUR, 3600);
        if ($retry > 0) {
            throw new AbuseCaseRefused(AbuseCaseRefused::TOO_MANY, retryAfter: $retry);
        }
    }

    /** @return array<string, string|bool|null> */
    private static function summary(AbuseReport $report, \DateTimeImmutable $now): array
    {
        return [
            'id' => $report->id,
            'reference' => $report->reference,
            'kind' => $report->kind->value,
            'address' => $report->address,
            'state' => $report->state->value,
            'created_at' => self::time($report->createdAt),
            'due_at' => self::time($report->dueAt),
            'overdue' => $report->overdue($now),
        ];
    }

    private static function time(?\DateTimeImmutable $at): ?string
    {
        return $at?->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
    }

    private static function id(mixed $id): string
    {
        return is_string($id) && preg_match('/^[a-f0-9]{32}$/D', $id) === 1 ? $id : throw new AbuseCaseRefused(AbuseCaseRefused::NOT_FOUND);
    }

    /** @param array<array-key, mixed> $query */
    private static function text(array $query, string $key): ?string
    {
        $value = $query[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** @param array<string, string> $details */
    private function record(string $type, ClientContext $client, string $staffId, AbuseReport $report, array $details = []): void
    {
        $this->audit->record($type, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId, 'report' => $report->id] + $details);
    }
}
