<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Providers;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\ProviderCredentialStatus;
use PaxofiCloud\Domain\Providers\ProviderConnection;

/**
 * Warns staff before the review date of a stored provider or payment gateway
 * key (THREAT-MODEL-DEPLOY-PIPELINE.md SA-1): 30, 14 and 7 days before, then
 * every day from 3 days before until it is replaced. The alert itself is sent
 * once a day per key. Hosting server tokens have their own (HO-78).
 */
final class CredentialReviewReminders
{
    public const int EVERY_SECONDS = 3600;
    private const array DAYS = [30, 14, 7];
    private const int DAILY_FROM = 3;
    private int $next = 0;

    /**
     * @param 'dev'|'staging'|'prod' $environment
     * @param \Closure(ProviderConnection, string, int): void $alert the key, its review date, whole days left (below 0 once it has passed)
     */
    public function __construct(private readonly ProviderCredentialStatus $credentials, private readonly string $environment, private readonly Clock $clock, private readonly \Closure $alert)
    {
    }

    public function runIfDue(): void
    {
        $now = $this->clock->now();
        if ($now->getTimestamp() < $this->next) {
            return;
        }
        $this->next = $now->getTimestamp() + self::EVERY_SECONDS;
        $today = $now->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0);
        $stored = $this->credentials->configured();
        foreach (ProviderConnection::cases() as $provider) {
            $review = $provider->perServer() ? null : ($stored[$provider->credentialId($this->environment)]['review_due_on'] ?? null);
            if ($review === null) {
                continue;
            }
            $days = intdiv($review->getTimestamp() - $today->getTimestamp(), 86_400);
            if ($days <= self::DAILY_FROM || in_array($days, self::DAYS, true)) {
                ($this->alert)($provider, $review->format('Y-m-d'), $days);
            }
        }
    }
}
