<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferOut;

/** The kinds of lock request (PV-275). */
final class LockRequest
{
    public const string LOCK = 'lock';
    public const string UNLOCK = 'unlock';
    public const string AUTH_CODE = 'auth_code';
    public const array KINDS = [self::LOCK, self::UNLOCK, self::AUTH_CODE];

    private function __construct()
    {
    }
}
