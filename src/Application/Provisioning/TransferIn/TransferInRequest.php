<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\TransferIn;

use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;

/**
 * One transfer as sent to a registrar (PV-261, PV-264): the domain, its
 * transfer code, the years included, the privacy the customer ordered and the
 * registrant from the invoice. No name servers: the domain keeps its own.
 * The code is never printed by var_dump or a stack trace.
 */
final readonly class TransferInRequest
{
    public function __construct(
        public string $domain,
        #[\SensitiveParameter]
        private string $authCode,
        public int $years,
        public WhoisPrivacy $privacy,
        public Registrant $registrant,
    ) {
    }

    /** Only an adapter reads it, to put it in the one transfer call. */
    public function authCode(): string
    {
        return $this->authCode;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['domain' => $this->domain, 'years' => $this->years, 'privacy' => $this->privacy->value, 'authCode' => '[sealed]'];
    }
}
