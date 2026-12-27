<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Hosting;

use PaxofiCloud\Application\Contracts\ProviderCredentialStatus;
use PaxofiCloud\Application\Hosting\HostingTokenReminders;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerState;
use PaxofiCloud\Tests\Support\InMemoryHostingServers;
use PaxofiCloud\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-HOSTING.md HO-78. */
final class HostingTokenRemindersTest extends TestCase
{
    public function testStaffAreWarnedOnTheRightDaysAndThenEveryDay(): void
    {
        $servers = new InMemoryHostingServers();
        foreach (['a' => ServerState::Open, 'b' => ServerState::Off, 'c' => ServerState::Draining] as $id => $state) {
            $servers->servers[str_repeat($id, 32)] = new HostingServer(str_repeat($id, 32), 'Web ' . $id, $id . '.example.com', $state, 200, 80);
        }
        // Server b is off, so it is not mentioned; server c has only the token for deleting.
        $status = new class () implements ProviderCredentialStatus {
            public function configured(): array
            {
                $token = ['updated_at' => new \DateTimeImmutable('2026-12-26T00:00:00Z'), 'review_due_on' => new \DateTimeImmutable('2027-06-30T00:00:00Z')];

                return ['whm-' . str_repeat('a', 32) . '-prod' => $token, 'whm-' . str_repeat('b', 32) . '-prod' => $token, 'whmdel-' . str_repeat('c', 32) . '-prod' => $token];
            }
        };
        $sent = [];
        $clock = new MutableClock(new \DateTimeImmutable('2027-05-25T23:30:00Z'));
        $reminders = new HostingTokenReminders($servers, $status, $clock, static function (string $id, string $name, string $expires, int $days, bool $deletes) use (&$sent): void {
            $sent[$deletes ? 'delete' : 'use'][] = $name . ' ' . $expires . ' ' . $days;
        });
        for ($day = 0; $day < 39; $day++) {
            $reminders->runOnce();
            $clock->advance('+1 day');
        }

        $days = [30, 14, 7, 3, 2, 1, 0, -1, -2];
        self::assertSame([
            'use' => array_map(static fn (int $d): string => 'Web a 2027-06-30 ' . $d, $days),
            'delete' => array_map(static fn (int $d): string => 'Web c 2027-06-30 ' . $d, $days),
        ], $sent);
    }
}
