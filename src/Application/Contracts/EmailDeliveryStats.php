<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Email\DeliveryCounts;

/**
 * Counts for the delivery alerts (email threat model E-17): per report
 * source, the messages sent and the messages with a hard-bounce or complaint
 * report since a time. Counts only, never ids, hashes or templates.
 */
interface EmailDeliveryStats
{
    /** @return array<string, DeliveryCounts> report source (brevo, postmark, resend) => counts */
    public function since(\DateTimeImmutable $since): array;
}
