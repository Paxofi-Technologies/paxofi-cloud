<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Privacy;

use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;

/** A request about to be written (PV-116). `accountId` null means staff, who may name any account's domain. */
final readonly class NewPrivacyChange
{
    public const string CUSTOMER = 'customer';
    public const string STAFF = 'staff';

    /** @param self::CUSTOMER|self::STAFF $requestedBy */
    public function __construct(
        public string $domainId,
        public ?string $accountId,
        public WhoisPrivacy $privacy,
        public string $requestedBy,
        public string $actorId,
        public ?string $reason,
        public ?\DateTimeImmutable $consentAt,
        public \DateTimeImmutable $now,
    ) {
        if (($privacy === WhoisPrivacy::Public) !== ($consentAt !== null)) {
            throw new \InvalidArgumentException('PV-115: public needs the consent time, private none.');
        }
        if ($requestedBy === self::STAFF && ($privacy !== WhoisPrivacy::Private || $reason === null)) {
            throw new \InvalidArgumentException('PV-123: staff only ask for private, with a reason.');
        }
    }
}
