<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Email\Delivery\EmailDeliveryFilter;

/**
 * The staff view of sent email and its delivery reports (E-15, M-23). Rows
 * carry no address, body or provider text.
 *
 * @phpstan-type DeliveryRow array{id: string, template: string, status: string, provider: ?string, attempts: int, last_error: ?string, created_at: string, sent_at: ?string, reports: int, outcome: ?string, reason: ?string, outcome_at: ?string}
 * @phpstan-type DeliveryEventRow array{provider: string, outcome: string, reason: ?string, occurred_at: string, received_at: string}
 */
interface EmailDeliveryReport
{
    /** @return list<DeliveryRow> newest first */
    public function page(EmailDeliveryFilter $filter, int $limit): array;

    /** @return list<DeliveryEventRow> oldest first */
    public function events(string $outboxId): array;
}
