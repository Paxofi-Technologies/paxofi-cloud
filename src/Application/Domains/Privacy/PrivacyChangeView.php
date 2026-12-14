<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Privacy;

use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;

/** One privacy change request as shown on a page (PV-116, PV-122): never who asked or why. */
final readonly class PrivacyChangeView
{
    public function __construct(
        public string $id,
        public WhoisPrivacy $privacy,
        public JobState $state,
        public ?string $code,
        public \DateTimeImmutable $requestedAt,
    ) {
    }

    public function isOpen(): bool
    {
        return in_array($this->state, [JobState::Queued, JobState::Running, JobState::RetryWait], true);
    }
}
