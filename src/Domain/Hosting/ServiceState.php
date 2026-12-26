<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Hosting;

/** The life of a hosting service (THREAT-MODEL-HOSTING.md HO-23, HO-31). */
enum ServiceState: string
{
    /** Server and user name are chosen; the account may or may not exist yet. */
    case Creating = 'creating';
    case Active = 'active';
    case Suspended = 'suspended';
    case Terminated = 'terminated';
    /** The order's job failed before an account existed; the domain is free again. */
    case Abandoned = 'abandoned';
}
