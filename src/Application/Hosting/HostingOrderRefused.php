<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

/** Why a hosting plan or its domain was refused (THREAT-MODEL-HOSTING.md HO-7 to HO-9). Fixed codes only. */
final class HostingOrderRefused extends \RuntimeException
{
    /** Hosting is not sold here yet (HO-27). */
    public const string UNAVAILABLE = 'hosting_unavailable';
    public const string PLAN_NOT_FOR_SALE = 'plan_not_for_sale';
    public const string INVALID_DOMAIN = 'invalid_domain';
    /** A public extension, or one of our own names. */
    public const string DOMAIN_NOT_ALLOWED = 'domain_not_allowed';
    public const string NOT_IN_CART = 'domain_not_in_cart';
    public const string NOT_YOURS = 'domain_not_yours';
    public const string UNPROVEN = 'domain_unproven';
    public const string ALREADY_HOSTED = 'already_hosted';
    public const string CART_FULL = 'cart_full';
    public const string TOO_MANY = 'too_many_requests';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Hosting refused: ' . $reason);
    }
}
