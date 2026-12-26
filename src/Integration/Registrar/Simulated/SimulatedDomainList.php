<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Simulated;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Domains\Existing\RegistrarDomain;
use PaxofiCloud\Application\Domains\Existing\RegistrarDomainList;
use PaxofiCloud\Application\Domains\Existing\RegistrarDomainLister;

/** Made-up domains for test sites, where the real list is never read (THREAT-MODEL-EXISTING-DOMAINS.md ED-5). */
final readonly class SimulatedDomainList implements RegistrarDomainLister
{
    /** Name before the registrar's own ending => [days until it expires, owner's email]. */
    private const array DOMAINS = [
        'simulate-ada-stores' => [200, 'ada@example.test'],
        'simulate-okafor-foods' => [45, 'okafor@example.test'],
        'simulate-okafor-farms' => [300, 'okafor@example.test'],
        'simulate-old-email' => [120, 'old.address@example.test'],
        'simulate-no-email' => [90, null],
        'simulate-expired' => [-10, 'ada@example.test'],
    ];

    /** ED-24: on for these, and not told by the one registrar that does not say. */
    private const array RENEW_THEMSELVES = ['simulate-okafor-foods', 'simulate-no-email'];
    private const string DOES_NOT_SAY = 'namecheap';

    public function __construct(private string $provider, private Clock $clock, string $appEnv)
    {
        if ($appEnv === 'production') {
            throw new \LogicException('The simulated domain list is never used in production.');
        }
    }

    public function provider(): string
    {
        return $this->provider;
    }

    public function simulated(): bool
    {
        return true;
    }

    public function listDomains(): RegistrarDomainList
    {
        $today = $this->clock->now()->setTime(0, 0);
        $domains = [];
        foreach (self::DOMAINS as $label => [$days]) {
            $expires = $today->modify(sprintf('%+d days', $days));
            $domains[] = new RegistrarDomain($label . '-' . $this->provider . '.com', $days > 0, $expires->modify('-2 years'), $expires, $this->provider === self::DOES_NOT_SAY ? null : in_array($label, self::RENEW_THEMSELVES, true));
        }

        return new RegistrarDomainList($domains);
    }

    public function ownerEmail(string $domain): ?string
    {
        foreach (self::DOMAINS as $label => [, $email]) {
            if (str_starts_with($domain, $label . '-')) {
                return $email;
            }
        }

        return null;
    }
}
