<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferIn;

/** The web tier's reads for transfers in (PV-259, PV-263, PV-270). It never reads a sealed code. */
interface DomainTransferInStore
{
    /** The account holding this name in `domains`, or null. */
    public function holder(string $name): ?string;

    /** PV-263: a transfer line for this name, in any account, in an order that is pending_payment, paid, fraud_review or fulfilling. */
    public function openTransfer(string $name): bool;

    /**
     * PV-270: the account's transfers placed since the given time, newest first.
     *
     * @return list<TransferInView>
     */
    public function transfers(string $accountId, \DateTimeImmutable $since, int $limit): array;
}
