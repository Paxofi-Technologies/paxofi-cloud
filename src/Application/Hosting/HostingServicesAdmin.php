<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingServiceStore;
use PaxofiCloud\Application\Contracts\HostingSuspensionStore;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Hosting\RenewalReminder;
use PaxofiCloud\Domain\Hosting\ServiceState;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * The admin Hosting accounts page (THREAT-MODEL-HOSTING.md HO-34, HO-51).
 * Staff cannot open a customer's cPanel. The only change here lets a held
 * list of suspensions go on.
 */
final readonly class HostingServicesAdmin
{
    public const int LIMIT = 100;

    public function __construct(private StaffAuthorizer $authorizer, private HostingServiceStore $services, private HostingSuspensionStore $suspensions, private HostingStepUp $stepUp, private Clock $clock, private AuditTrail $audit)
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
                'paid_until' => $s['paid_until']?->format(\DATE_ATOM),
                // Past the day it should have been suspended, and still running.
                'late_and_running' => $s['state'] === ServiceState::Active->value && $s['paid_until'] !== null && $s['paid_until']->modify('+' . (RenewalReminder::SUSPEND_DAYS + 1) . ' days') <= $now,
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

    /** Yesterday in Lagos: a list can still be released the next morning. */
    private function since(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('Africa/Lagos'))->modify('-1 day')->format('Y-m-d');
    }
}
