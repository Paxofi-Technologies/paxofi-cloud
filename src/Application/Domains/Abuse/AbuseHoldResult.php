<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Abuse;

/** What the store did with a hold action, checked under the domain's order lock (PV-336 to PV-338). */
final readonly class AbuseHoldResult
{
    public const string DONE = 'done';
    public const string NOT_FOUND = 'domain_not_found';
    public const string ALREADY_HELD = 'already_on_hold';
    public const string NOT_HELD = 'not_on_hold';
    /** PV-338: the member who placed a hold cannot lift it. */
    public const string SAME_STAFF = 'second_person_required';
    public const string ALREADY_RECORDED = 'registrar_hold_recorded';

    public function __construct(
        public string $result,
        public ?string $holdId = null,
        public ?string $accountId = null,
        public ?string $domainName = null,
        public ?string $category = null,
        public ?string $ownerEmail = null,
        public ?string $ownerName = null,
    ) {
    }
}
