<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Billing\Documents;

final class InvoicePdfRefused extends \RuntimeException
{
    public const string NOT_FOUND = 'not_found';
    /** PD-4: the seller's details are not set on this server. */
    public const string UNAVAILABLE = 'invoice_pdf_unavailable';
    public const string THROTTLED = 'throttled';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Invoice PDF refused: ' . $reason);
    }
}
