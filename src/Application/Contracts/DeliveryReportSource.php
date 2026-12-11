<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Email\Delivery\DeliveryEvent;
use PaxofiCloud\Application\Email\Delivery\DeliveryWebhookRejected;

/**
 * One provider's delivery-report webhook (email threat model E-15): how its
 * requests are authenticated, and how its body becomes delivery events.
 */
interface DeliveryReportSource
{
    /** 'brevo', 'postmark' or 'resend'. */
    public function provider(): string;

    /**
     * Checks the request's credentials before the body is parsed.
     *
     * @param array<string, string> $headers lower-case names, single values only
     * @throws DeliveryWebhookRejected
     */
    public function authenticate(string $rawBody, array $headers, \DateTimeImmutable $now): void;

    /**
     * The events in an authenticated body we keep; opens, clicks and other
     * kinds are left out.
     *
     * @param array<string, string> $headers
     * @return list<DeliveryEvent>
     * @throws DeliveryWebhookRejected when the body cannot be read
     */
    public function events(string $rawBody, array $headers): array;
}
