<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\HostingClosureStore;
use PaxofiCloud\Application\Contracts\HostingServiceStore;
use PaxofiCloud\Application\Contracts\HostingSuspensionStore;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Hosting\RenewalReminder;
use PaxofiCloud\Domain\Hosting\ServiceState;
use PaxofiCloud\Domain\Hosting\StopCause;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * The admin Hosting accounts page (THREAT-MODEL-HOSTING.md HO-34, HO-51).
 * Staff cannot open a customer's cPanel. They can let a held list of
 * suspensions go on, stop an account and lift that, and give a late customer
 * more time (HO-54).
 */
final readonly class HostingServicesAdmin
{
    public const int LIMIT = 100;

    public function __construct(private StaffAuthorizer $authorizer, private HostingServiceStore $services, private HostingSuspensionStore $suspensions, private HostingClosureStore $closures, private HostingStepUp $stepUp, private Clock $clock, private AuditTrail $audit, private EmailOutbox $outbox)
    {
    }

    /**
     * @return array{services: list<array<string, mixed>>, limit: int, hold: array<string, mixed>|null}
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function overview(string $staffId, ClientContext $client, string $domain): array
    {
        $this->authorizer->authorize($staffId, Permission::CustomerView, $client);
        $prefix = substr((string) preg_replace('/[^a-z0-9.-]/', '', strtolower($domain)), 0, 253);

        $now = $this->clock->now();
        $hold = $this->suspensions->waitingHold($this->since());

        return [
            'services' => array_map(static fn (array $s): array => [
                'created_at' => $s['created_at']->format(\DATE_ATOM),
                'removed_at' => $s['removed_at']?->format(\DATE_ATOM),
                'paid_until' => $s['paid_until']?->format(\DATE_ATOM),
                // Past the day it should have been suspended, and still running.
                'late_and_running' => $s['state'] === ServiceState::Active->value && $s['paid_until'] !== null && $s['paid_until']->modify('+' . (RenewalReminder::SUSPEND_DAYS + $s['extra_days'] + 1) . ' days') <= $now,
                // HO-72: once per paid period, while the renewal can still be paid.
                'can_give_days' => $s['renewal_invoice'] !== null && $s['renews'] && $s['extra_days'] === 0 && in_array($s['state'], [ServiceState::Active->value, ServiceState::Suspended->value], true),
                'closure' => $s['closure'] === null ? null : [
                    'kept_until' => $s['closure']['kept_until']->format(\DATE_ATOM),
                    'noticed_at' => $s['closure']['noticed_at']?->format(\DATE_ATOM),
                    'hold' => $s['closure']['hold'] === null ? null : ['at' => $s['closure']['hold']['at']->format(\DATE_ATOM)] + $s['closure']['hold'],
                    'comeback' => $s['closure']['comeback'],
                ],
                'stop' => $s['stop'] === null ? null : ['at' => $s['stop']['at']->format(\DATE_ATOM)] + $s['stop'],
            ] + $s, $this->services->search($prefix, self::LIMIT)),
            'limit' => self::LIMIT,
            'hold' => $hold === null ? null : ['services' => array_map(static fn (array $h): array => ['domain' => $h['domain'], 'paid_until' => $h['paid_until']->format(\DATE_ATOM)], $hold['services'])] + $hold,
        ];
    }

    /**
     * HO-51: lets the services of a held day be suspended, in the next working hours and only if still unpaid then.
     *
     * @param array<array-key, mixed> $input day, code
     * @throws HostingChangeRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function release(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::ServiceSuspendBilling, $client);
        $this->stepUp->verify($staffId, $input['code'] ?? null, $client);
        $day = $input['day'] ?? null;
        if (count($input) !== 2 || !is_string($day) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) !== 1) {
            throw new HostingChangeRefused(HostingChangeRefused::INVALID);
        }
        // Only the list the page shows: an older one may hold customers who are fine by now.
        $shown = $this->suspensions->waitingHold($this->since())['day'] ?? null;
        $count = $shown === $day ? $this->suspensions->release($day, $staffId, $this->clock->now()) : null;
        if ($count === null) {
            throw new HostingChangeRefused(HostingChangeRefused::CHANGED_ELSEWHERE);
        }
        $this->audit->record(AuditEventType::HOSTING_SUSPENSIONS_RELEASED, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId, 'day' => $day, 'services' => $count]);
    }

    /**
     * HO-54: stops an account at once, also at night. The customer is told the fixed reason, never the note.
     *
     * @param array<array-key, mixed> $input service_id, cause, note, code
     * @throws HostingChangeRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function stop(string $staffId, ClientContext $client, array $input): void
    {
        [$serviceId, $note] = $this->checked(Permission::HostingSuspend, $staffId, $client, $input, 'cause');
        $cause = is_string($input['cause'] ?? null) ? StopCause::tryFrom($input['cause']) : null;
        if ($cause === null) {
            throw new HostingChangeRefused(HostingChangeRefused::INVALID);
        }
        self::done($this->suspensions->stop($serviceId, $cause, $note, $staffId, $this->clock->now()));
        $this->audit->record(AuditEventType::HOSTING_STOPPED_BY_STAFF, AuditEvent::SUCCESS, $client, accountId: $this->suspensions->facts($serviceId)?->accountId, details: ['actor' => $staffId, 'service' => $serviceId, 'cause' => $cause->value]);
    }

    /**
     * HO-54: an account that is also unpaid stays suspended.
     *
     * @param array<array-key, mixed> $input service_id, note, code
     * @throws HostingChangeRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function lift(string $staffId, ClientContext $client, array $input): void
    {
        [$serviceId, $note] = $this->checked(Permission::HostingSuspend, $staffId, $client, $input);
        self::done($this->suspensions->lift($serviceId, $note, $staffId, $this->clock->now()));
        $this->audit->record(AuditEventType::HOSTING_STOP_LIFTED, AuditEvent::SUCCESS, $client, accountId: $this->suspensions->facts($serviceId)?->accountId, details: ['actor' => $staffId, 'service' => $serviceId]);
    }

    /**
     * HO-54, HO-72: 1 to 14 more days to pay, once per paid period.
     *
     * @param array<array-key, mixed> $input service_id, days, note, code
     * @throws HostingChangeRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function giveDays(string $staffId, ClientContext $client, array $input): void
    {
        [$serviceId, $note] = $this->checked(Permission::ServiceSuspendBilling, $staffId, $client, $input, 'days');
        $days = $input['days'] ?? null;
        if (!is_int($days) || $days < 1 || $days > RenewalReminder::MAX_EXTRA_DAYS) {
            throw new HostingChangeRefused(HostingChangeRefused::INVALID);
        }
        $facts = $this->suspensions->facts($serviceId) ?? throw new HostingChangeRefused(HostingChangeRefused::NOT_FOUND);
        self::done($this->suspensions->giveDays($serviceId, $days, $note, $staffId, $this->clock->now(), function (bool $runs) use ($facts, $days): void {
            try {
                $to = new EmailAddress((string) $facts->ownerEmail);
            } catch (\InvalidArgumentException) {
                return;
            }
            $this->outbox->enqueue($to, EmailTemplates::HOSTING_STATE, [
                'name' => $facts->ownerName,
                'stage' => 'more_time',
                'domain' => $facts->domain,
                'plan' => $facts->planName,
                'paid_until' => $facts->paidUntil->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                'extra_days' => (string) $days,
                // A stop by staff is not ended by more time to pay.
                'runs' => $runs && $facts->stopCause === null ? '1' : '0',
                'invoice' => (string) $facts->invoiceNumber,
                'total_minor' => (string) $facts->totalMinor,
                'currency' => (string) $facts->currency?->value,
            ]);
        }));
        $this->audit->record(AuditEventType::HOSTING_EXTRA_DAYS_GIVEN, AuditEvent::SUCCESS, $client, accountId: $facts->accountId, details: ['actor' => $staffId, 'service' => $serviceId, 'days' => $days, 'term_end' => $facts->paidUntil->format('Y-m-d')]);
    }

    /**
     * HO-84: the files of an ended service are not deleted until somebody lifts this.
     *
     * @param array<array-key, mixed> $input service_id, note, code
     * @throws HostingChangeRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function keep(string $staffId, ClientContext $client, array $input): void
    {
        [$serviceId, $note] = $this->checked(Permission::HostingSuspend, $staffId, $client, $input);
        self::done($this->closures->hold($serviceId, $note, $staffId, $this->clock->now()));
        $this->audit->record(AuditEventType::HOSTING_KEPT, AuditEvent::SUCCESS, $client, accountId: $this->suspensions->facts($serviceId)?->accountId, details: ['actor' => $staffId, 'service' => $serviceId]);
    }

    /**
     * @param array<array-key, mixed> $input service_id, note, code
     * @throws HostingChangeRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function stopKeeping(string $staffId, ClientContext $client, array $input): void
    {
        [$serviceId, $note] = $this->checked(Permission::HostingSuspend, $staffId, $client, $input);
        self::done($this->closures->liftHold($serviceId, $note, $staffId, $this->clock->now()));
        $this->audit->record(AuditEventType::HOSTING_KEPT_LIFTED, AuditEvent::SUCCESS, $client, accountId: $this->suspensions->facts($serviceId)?->accountId, details: ['actor' => $staffId, 'service' => $serviceId]);
    }

    /**
     * Permission, shape, then the fresh code.
     *
     * @param array<array-key, mixed> $input
     * @return array{string, string} the service's ID, the note
     * @throws HostingChangeRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    private function checked(Permission $permission, string $staffId, ClientContext $client, array $input, ?string $also = null): array
    {
        $this->authorizer->authorize($staffId, $permission, $client);
        $this->stepUp->verify($staffId, $input['code'] ?? null, $client);
        $serviceId = $input['service_id'] ?? null;
        $note = is_string($input['note'] ?? null) ? trim($input['note']) : '';
        if (array_diff(array_keys($input), ['service_id', 'note', 'code', $also ?? 'code']) !== [] || !is_string($serviceId) || preg_match('/^[a-f0-9]{32}$/D', $serviceId) !== 1
            || preg_match('/^[^\p{Cc}]{1,500}$/Du', $note) !== 1) {
            throw new HostingChangeRefused(HostingChangeRefused::INVALID);
        }

        return [$serviceId, $note];
    }

    /** @throws HostingChangeRefused */
    private static function done(string $result): void
    {
        if ($result !== HostingSuspensionStore::DONE) {
            throw new HostingChangeRefused(match ($result) {
                HostingSuspensionStore::NOT_FOUND => HostingChangeRefused::NOT_FOUND,
                HostingSuspensionStore::NOTHING_DUE => HostingChangeRefused::NOTHING_DUE,
                default => HostingChangeRefused::CHANGED_ELSEWHERE,
            });
        }
    }

    /** Yesterday in Lagos: a list can still be released the next morning. */
    private function since(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('Africa/Lagos'))->modify('-1 day')->format('Y-m-d');
    }
}
