<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Providers;

use PaxofiCloud\Application\Contracts\ProviderCredentialStatus;
use PaxofiCloud\Application\Providers\CredentialReviewReminders;
use PaxofiCloud\Domain\Providers\ProviderConnection;
use PaxofiCloud\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-DEPLOY-PIPELINE.md SA-1. */
final class CredentialReviewRemindersTest extends TestCase
{
    public function testStaffAreWarnedOnTheRightDaysAndThenEveryDayUntilTheKeyIsReplaced(): void
    {
        $status = new class () implements ProviderCredentialStatus {
            public string $gateway = '2027-06-30';

            public function configured(): array
            {
                $at = static fn (string $day): array => ['updated_at' => new \DateTimeImmutable('2026-06-30T00:00:00Z'), 'review_due_on' => new \DateTimeImmutable($day . 'T00:00:00Z')];

                // Another environment's key and a hosting server's token (HO-78 warns about that one) are not mentioned.
                return ['paystack-prod' => $at($this->gateway), 'namecheap-prod' => $at('2028-01-01'), 'dynadot-staging' => $at('2027-06-30'), 'whm-' . str_repeat('a', 32) . '-prod' => $at('2027-06-30')];
            }
        };
        $sent = [];
        $clock = new MutableClock(new \DateTimeImmutable('2027-05-25T23:30:00Z'));
        $reminders = new CredentialReviewReminders($status, 'prod', $clock, static function (ProviderConnection $provider, string $date, int $days) use (&$sent): void {
            $sent[] = $provider->value . ' ' . $date . ' ' . $days;
        });
        for ($day = 0; $day < 45; $day++) {
            if ($day === 38) {
                $status->gateway = '2028-07-01';
            }
            $reminders->runIfDue();
            $reminders->runIfDue();
            $clock->advance('+1 day');
        }

        self::assertSame(array_map(static fn (int $d): string => 'paystack 2027-06-30 ' . $d, [30, 14, 7, 3, 2, 1, 0, -1]), $sent);
    }
}
