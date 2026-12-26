<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Provisioning;

/** What a job delivers; one per order line kind (PV-4). */
enum JobKind: string
{
    case DomainRegister = 'domain_register';
    case DomainRenew = 'domain_renew';
    case DomainTransferIn = 'domain_transfer_in';
    /** THREAT-MODEL-HOSTING.md HO-11. */
    case HostingCreate = 'hosting_create';
    /** THREAT-MODEL-HOSTING.md HO-43: a larger plan that was paid for. */
    case HostingChange = 'hosting_change';
    /** A paid renewal gives the service its next term (HO-47). */
    case HostingRenew = 'hosting_renew';
}
