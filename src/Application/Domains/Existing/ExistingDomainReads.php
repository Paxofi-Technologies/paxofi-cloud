<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Application\Domains\Sync\DomainReader;
use PaxofiCloud\Application\Domains\Sync\DomainReading;

/**
 * Reads one domain and its owner's email at a registrar, just before it is
 * given to a customer (THREAT-MODEL-EXISTING-DOMAINS.md ED-1, ED-8, ED-11).
 */
final readonly class ExistingDomainReads
{
    /** @var array<string, DomainReader> */
    private array $readers;
    /** @var array<string, RegistrarDomainLister> registrars whose owner email can be read */
    private array $listers;

    /**
     * @param list<DomainReader> $readers
     * @param list<RegistrarDomainLister> $listers
     */
    public function __construct(array $readers, array $listers, private ProviderCircuit $circuit, string $appEnv, private ?Logger $logger = null)
    {
        $byProvider = [];
        foreach ($readers as $reader) {
            // ED-5: a test site never puts a real customer's domain in an account, nor production a made-up one.
            if ($reader->simulated() !== ($appEnv === 'production')) {
                $byProvider[$reader->provider()] = $reader;
            }
        }
        $this->readers = $byProvider;
        $this->listers = array_combine(array_map(static fn (RegistrarDomainLister $l): string => $l->provider(), $listers), $listers);
    }

    /** @return list<string> registrars that may be asked now */
    public function open(): array
    {
        return array_values(array_filter(array_keys($this->readers), fn (string $registrar): bool => $this->circuit->wait($registrar) === 0));
    }

    /** @return list<string> registrars that may be asked now and give the owner's email */
    public function openWithOwners(): array
    {
        return array_values(array_filter($this->open(), $this->givesOwners(...)));
    }

    public function givesOwners(string $registrar): bool
    {
        return isset($this->listers[$registrar], $this->readers[$registrar]);
    }

    public function simulated(string $registrar): bool
    {
        return $this->readers[$registrar]->simulated();
    }

    public function domain(string $registrar, string $name, \DateTimeImmutable $expiry): DomainReading
    {
        try {
            return $this->readers[$registrar]->readDomain($name, $expiry);
        } catch (\Throwable $e) {
            $this->logger?->error('domains.existing_read_failed', ['registrar' => $registrar, 'exception' => $e::class]);

            return DomainReading::unknown(DomainReading::REGISTRAR_ERROR);
        }
    }

    /**
     * The owner's email, or null when the registrar holds none that is usable.
     *
     * @throws RegistrarListFailed
     */
    public function owner(string $registrar, string $name): ?string
    {
        $email = $this->listers[$registrar]->ownerEmail($name);

        return OwnerHint::of($email) === null ? null : $email;
    }
}
