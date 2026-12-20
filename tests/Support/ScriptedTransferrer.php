<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Provisioning\TransferIn\DomainTransferrer;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInRequest;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInStatus;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;

/** A transferrer that answers from scripts and records what it was sent. */
final class ScriptedTransferrer implements DomainTransferrer
{
    /** @var list<TransferInRequest> */
    public array $sent = [];
    /** @var list<string> */
    public array $statusReads = [];
    /** @var list<JobOutcome> */
    public array $transferAnswers = [];
    /** @var list<TransferInStatus> */
    public array $statusAnswers = [];
    /** @var list<array{string, WhoisPrivacy}> */
    public array $privacyCalls = [];
    /** @var list<JobOutcome|null> PV-301: null (the default) means the transfer carried the privacy. */
    public array $privacyAnswers = [];

    public function __construct(private string $provider = 'domainnameapi', private bool $simulated = false)
    {
    }

    public function provider(): string
    {
        return $this->provider;
    }

    public function simulated(): bool
    {
        return $this->simulated;
    }

    public function transfer(TransferInRequest $request): JobOutcome
    {
        $this->sent[] = $request;

        return array_shift($this->transferAnswers) ?? JobOutcome::succeeded();
    }

    public function transferStatus(string $domain): TransferInStatus
    {
        $this->statusReads[] = $domain;

        return array_shift($this->statusAnswers) ?? throw new \LogicException('Unexpected status read.');
    }

    public function applyPrivacy(string $domain, WhoisPrivacy $privacy): ?JobOutcome
    {
        $this->privacyCalls[] = [$domain, $privacy];

        return array_shift($this->privacyAnswers);
    }
}
