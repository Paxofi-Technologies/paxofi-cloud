<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\TransferOut\DomainLocker;
use PaxofiCloud\Application\Domains\TransferOut\TransferCodeRead;
use PaxofiCloud\Application\Domains\TransferOut\TransferOutStatus;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/** A locker that answers from scripts and records its calls (PV-277, PV-278, PV-281). */
final class ScriptedLocker implements DomainLocker
{
    /** @var list<array{string, string}> */
    public array $calls = [];

    /**
     * @param list<JobOutcome> $locks
     * @param list<TransferCodeRead> $codes
     * @param list<TransferOutStatus> $statuses
     */
    public function __construct(
        private string $provider = 'domainnameapi',
        private bool $simulated = true,
        private array $locks = [],
        private array $codes = [],
        private array $statuses = [],
    ) {
    }

    public function provider(): string
    {
        return $this->provider;
    }

    public function simulated(): bool
    {
        return $this->simulated;
    }

    public function setLock(string $domain, bool $locked): JobOutcome
    {
        $this->calls[] = [$locked ? 'lock' : 'unlock', $domain];

        return array_shift($this->locks) ?? JobOutcome::succeeded();
    }

    public function authCode(string $domain): TransferCodeRead
    {
        $this->calls[] = ['auth_code', $domain];

        return array_shift($this->codes) ?? TransferCodeRead::code('Code-123456');
    }

    public function transferOutStatus(string $domain): TransferOutStatus
    {
        $this->calls[] = ['status', $domain];

        return array_shift($this->statuses) ?? TransferOutStatus::none();
    }
}
