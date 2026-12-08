<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Payments;

/**
 * Where refunded money goes (PY-22, PT-42): back through the gateway to the
 * original transaction, or to the paying account's credit. There is no
 * third place; no account or card number is ever accepted.
 */
enum RefundDestination: string
{
    case Gateway = 'gateway';
    case Credit = 'credit';
}
