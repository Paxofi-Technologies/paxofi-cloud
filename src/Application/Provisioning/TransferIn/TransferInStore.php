<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\TransferIn;

/** The transfer-in handler's reads and writes (PV-262, PV-265 to PV-267). */
interface TransferInStore
{
    public function line(string $orderId, int $lineNo): ?TransferInLine;

    /** PV-266: the registrar accepted the transfer; set once, never moved. */
    public function markSent(string $orderId, int $lineNo, \DateTimeImmutable $at): void;

    /**
     * PV-267: one `domains` row for the line (a second is ignored), the
     * transfer's completion time, and the sealed code purged.
     */
    public function record(TransferredDomain $domain): void;

    /** PV-262: the sealed code is set to NULL with the time; nothing else changes. */
    public function purgeCode(string $orderId, int $lineNo, \DateTimeImmutable $at): void;

    /**
     * PV-262: purge the codes of transfers whose order expired, was
     * cancelled or refunded, or that are older than the given days without a
     * transfer sent. Returns how many were purged.
     */
    public function purgeAbandoned(\DateTimeImmutable $now, int $unsentDays): int;
}
