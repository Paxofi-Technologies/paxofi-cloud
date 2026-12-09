<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

/**
 * The gateway answered a refund request with a definite no: no refund was
 * created, so the refund is failed rather than left to be looked up (PY-27).
 */
final class GatewayRefundRefused extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The gateway refused the refund.');
    }
}
