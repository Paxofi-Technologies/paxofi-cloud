<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

/**
 * Until when an invoice or order can be paid. Invoices are never edited, so
 * the extra days that staff gave for a hosting renewal are added when the
 * date is read (THREAT-MODEL-HOSTING.md HO-72).
 */
final class InvoiceDeadline
{
    private const string DAYS = 'SELECT xd.days FROM hosting_renewals xr JOIN hosting_extra_days xd ON xd.service_id = xr.service_id AND xd.term_end = xr.term_start WHERE xr.order_id = ';
    /** Of invoice `i`. */
    public const string INVOICE = 'DATE_ADD(i.expires_at, INTERVAL COALESCE((' . self::DAYS . 'i.order_id LIMIT 1), 0) DAY)';
    /** Of order `o`. */
    public const string ORDER = 'DATE_ADD(o.expires_at, INTERVAL COALESCE((' . self::DAYS . 'o.id LIMIT 1), 0) DAY)';

    private function __construct()
    {
    }
}
