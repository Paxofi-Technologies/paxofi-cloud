<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Payments\Transfers\IssuedTransferAccount;
use PaxofiCloud\Application\Payments\Transfers\TransferAccountRequest;
use PaxofiCloud\Application\Payments\Transfers\TransferVerification;

/**
 * Bank transfer accounts at a gateway (THREAT-MODEL-PAYMENTS.md §21). Only
 * the payments worker holds one, because it needs the gateway key (PY-3).
 */
interface BankTransferGateway
{
    /**
     * Creates (or finds) the customer at the gateway and gives them a
     * receiving account number (BT-2, BT-4).
     *
     * @throws GatewayUnavailable
     */
    public function openAccount(TransferAccountRequest $request): IssuedTransferAccount;

    /**
     * The gateway's own answer about one payment, named by the gateway's
     * reference (BT-5). A payment the gateway does not know is NotFound.
     *
     * @throws GatewayUnavailable
     */
    public function verifyTransfer(string $reference): TransferVerification;
}
