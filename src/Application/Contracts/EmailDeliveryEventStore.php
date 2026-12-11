<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Email\Delivery\DeliveryEvent;

/** Delivery reports matched to the outbox rows they describe (E-15). */
interface EmailDeliveryEventStore
{
    /**
     * Stores the event against its outbox row. Returns false, storing nothing,
     * when no row sent through that provider matches both the message and the
     * recipient, when the event was seen before, or when the row already holds
     * its maximum number of events.
     */
    public function record(DeliveryEvent $event, \DateTimeImmutable $now): bool;
}
