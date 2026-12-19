<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Provisioning;

/** What a job delivers; one per order line kind (PV-4). */
enum JobKind: string
{
    case DomainRegister = 'domain_register';
    case DomainRenew = 'domain_renew';
    case DomainTransferIn = 'domain_transfer_in';
}
