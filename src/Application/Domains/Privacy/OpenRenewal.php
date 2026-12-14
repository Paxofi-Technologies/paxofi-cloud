<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Privacy;

/** A renewal order of a domain that is still open (PV-143): placed, paid, held or being fulfilled. */
final readonly class OpenRenewal
{
    public function __construct(
        public string $orderId,
        public string $orderNumber,
        public string $invoiceNumber,
    ) {
    }

    /** @return array{order_id: string, order_number: string, invoice_number: string} */
    public function toArray(): array
    {
        return ['order_id' => $this->orderId, 'order_number' => $this->orderNumber, 'invoice_number' => $this->invoiceNumber];
    }
}
