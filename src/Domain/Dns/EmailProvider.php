<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Dns;

/** The email services a customer can set up in one step (THREAT-MODEL-PROVISIONING.md PV-367). */
enum EmailProvider: string
{
    case Google = 'google';
    case Microsoft = 'microsoft';
    case Zoho = 'zoho';
}
