<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Email\Delivery;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\EmailDeliveryReport;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * The admin "Email delivery" page (email threat model E-15, M-23). Needs
 * `customer.view`. Shows what was sent and what the provider reported, never
 * an address. Looking up one address is audited with a hash prefix only, at
 * most once a minute per staff member and address.
 */
final readonly class EmailDeliveryViewer
{
    public const int PAGE_SIZE = 50;

    public function __construct(
        private StaffAuthorizer $authorizer,
        private EmailDeliveryReport $report,
        private RateLimiter $limiter,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @param array<array-key, mixed> $input
     * @return array{messages: list<array<string, mixed>>, next_before: ?string, outcomes: list<string>, statuses: list<string>}
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     * @throws \InvalidArgumentException
     */
    public function page(string $staffId, array $input, ClientContext $client): array
    {
        $this->authorizer->authorize($staffId, Permission::CustomerView, $client);
        $filter = EmailDeliveryFilter::from($input);
        $rows = $this->report->page($filter, self::PAGE_SIZE + 1);
        $more = count($rows) > self::PAGE_SIZE;
        $rows = array_slice($rows, 0, self::PAGE_SIZE);

        if ($filter->recipientHash !== null
            && $this->limiter->hit('email-delivery-lookup:' . $staffId . ':' . $filter->recipientHash, 1, 60) === 0) {
            $this->audit->record(AuditEventType::EMAIL_DELIVERY_LOOKUP, AuditEvent::SUCCESS, $client, details: [
                'subject' => $staffId,
                'recipient_hash_prefix' => substr($filter->recipientHash, 0, 12),
                'rows' => count($rows),
            ]);
        }
        $last = $rows === [] ? null : $rows[array_key_last($rows)];

        return [
            'messages' => $rows,
            'next_before' => $more && $last !== null ? $last['id'] : null,
            'outcomes' => array_map(static fn (DeliveryOutcome $o): string => $o->value, DeliveryOutcome::cases()),
            'statuses' => EmailDeliveryFilter::STATUSES,
        ];
    }

    /**
     * @return array{events: list<array<string, mixed>>}
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     * @throws \InvalidArgumentException
     */
    public function events(string $staffId, mixed $outboxId, ClientContext $client): array
    {
        $this->authorizer->authorize($staffId, Permission::CustomerView, $client);
        if (!is_string($outboxId) || preg_match('/^[a-f0-9]{32}$/', $outboxId) !== 1) {
            throw new \InvalidArgumentException('id');
        }

        return ['events' => $this->report->events($outboxId)];
    }
}
