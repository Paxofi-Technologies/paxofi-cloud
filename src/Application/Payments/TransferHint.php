<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use PaxofiCloud\Application\Payments\Transfers\TransferReference;
use PaxofiCloud\Domain\Payments\Gateway;

/**
 * A genuine webhook about a bank transfer into one of our transfer accounts,
 * named by the gateway's own reference (THREAT-MODEL-PAYMENTS.md BT-5). Like
 * WebhookHint it is only a reason to ask the gateway, never proof of money.
 */
final readonly class TransferHint
{
    public function __construct(public Gateway $gateway, public string $reference, public string $event)
    {
        if (TransferReference::valid($reference) === null) {
            throw new \InvalidArgumentException('Not a transfer reference.');
        }
        if (preg_match('/^[a-z]+(\.[a-z_]+){1,2}$/D', $event) !== 1) {
            throw new \InvalidArgumentException('Webhook event names are plain dotted words.');
        }
    }
}
