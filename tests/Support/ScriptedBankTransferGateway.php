<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\BankTransferGateway;
use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Payments\Transfers\IssuedTransferAccount;
use PaxofiCloud\Application\Payments\Transfers\TransferAccountRequest;
use PaxofiCloud\Application\Payments\Transfers\TransferVerification;

/** Paystack's transfer accounts, answering from a script; each answer is used once. */
final class ScriptedBankTransferGateway implements BankTransferGateway
{
    /** @var list<IssuedTransferAccount|GatewayUnavailable> */
    public array $opened = [];
    /** @var list<TransferVerification|GatewayUnavailable> */
    public array $verified = [];
    /** @var list<TransferAccountRequest> */
    public array $requests = [];

    public function openAccount(TransferAccountRequest $request): IssuedTransferAccount
    {
        $this->requests[] = $request;
        $next = array_shift($this->opened) ?? throw new \LogicException('No answer scripted.');
        if ($next instanceof GatewayUnavailable) {
            throw $next;
        }

        return $next;
    }

    public function verifyTransfer(string $reference): TransferVerification
    {
        $next = array_shift($this->verified) ?? throw new \LogicException('No answer scripted.');
        if ($next instanceof GatewayUnavailable) {
            throw $next;
        }

        return $next;
    }
}
