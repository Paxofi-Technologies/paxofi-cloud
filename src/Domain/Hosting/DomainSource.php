<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Hosting;

/** Where the domain of a hosting plan comes from (THREAT-MODEL-HOSTING.md HO-7). */
enum DomainSource: string
{
    /** A new registration in the same cart. */
    case Cart = 'cart';
    /** A domain this account already has with us. */
    case Account = 'account';
    /** A domain held elsewhere, proven with a TXT record (HO-8). */
    case Outside = 'outside';
}
