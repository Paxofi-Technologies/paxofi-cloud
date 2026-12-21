<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Registration;

use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Domain\Money\Currency;

/** One paid domain line as the handler reads it: the order line, the invoice's frozen bill-to and the owner's email (PV-17). */
final readonly class RegistrationLine
{
    public function __construct(
        public string $orderId,
        public int $lineNo,
        public string $accountId,
        public string $domain,
        public int $years,
        public int $priceMinor,
        public Currency $currency,
        public string $registrar,
        public string $billToName,
        public ?string $billToCompany,
        public string $billToLine1,
        public ?string $billToLine2,
        public string $billToCity,
        public string $billToRegion,
        public ?string $billToPostcode,
        public string $billToCountry,
        public string $billToPhone,
        public ?string $ownerEmail,
        /** PV-109: read from the line (a staff switch to private wins), never from the request that placed the order. */
        public WhoisPrivacy $privacy = WhoisPrivacy::Private,
    ) {
    }

    /** PV-318: the same line after a move to another registrar. */
    public function withRegistrar(string $registrar): self
    {
        return new self(
            $this->orderId,
            $this->lineNo,
            $this->accountId,
            $this->domain,
            $this->years,
            $this->priceMinor,
            $this->currency,
            $registrar,
            $this->billToName,
            $this->billToCompany,
            $this->billToLine1,
            $this->billToLine2,
            $this->billToCity,
            $this->billToRegion,
            $this->billToPostcode,
            $this->billToCountry,
            $this->billToPhone,
            $this->ownerEmail,
            $this->privacy,
        );
    }
}
