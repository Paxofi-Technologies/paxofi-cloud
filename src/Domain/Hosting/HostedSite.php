<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Hosting;

/** What a hosted domain's DNS should say, as last read from its server (THREAT-MODEL-HOSTING.md HO-38, HO-79). */
final readonly class HostedSite
{
    /** @param ?HostedMail $mail null until the server has given it */
    public function __construct(public string $address, public ?HostedMail $mail = null)
    {
    }
}
