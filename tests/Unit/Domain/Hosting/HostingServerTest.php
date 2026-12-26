<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Domain\Hosting;

use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerHostName;
use PaxofiCloud\Domain\Hosting\ServerReading;
use PaxofiCloud\Domain\Hosting\ServerState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-HOSTING.md HO-3, HO-4 (H-02, H-10). */
final class HostingServerTest extends TestCase
{
    private const string NOW = '2026-12-26T12:00:00Z';

    /** @return iterable<string, array{ServerState, int, int, string, bool}> */
    public static function rooms(): iterable
    {
        yield 'open, fresh, under both limits' => [ServerState::Open, 99, 79, '2026-12-26T11:30:01Z', true];
        yield 'reading 30 minutes old' => [ServerState::Open, 1, 1, '2026-12-26T11:30:00Z', false];
        yield 'at the account limit' => [ServerState::Open, 100, 1, self::NOW, false];
        yield 'at the disk limit' => [ServerState::Open, 1, 80, self::NOW, false];
        yield 'full' => [ServerState::Full, 1, 1, self::NOW, false];
        yield 'draining' => [ServerState::Draining, 1, 1, self::NOW, false];
        yield 'off' => [ServerState::Off, 1, 1, self::NOW, false];
    }

    #[DataProvider('rooms')]
    public function testRoomForANewAccount(ServerState $state, int $accounts, int $disk, string $readAt, bool $room): void
    {
        $server = new HostingServer('a', 'One', 'one.hosting.test', $state, 100, 80, new ServerReading($accounts, $disk, []), new \DateTimeImmutable($readAt));

        self::assertSame($room, $server->hasRoom(new \DateTimeImmutable(self::NOW)));
    }

    public function testAServerNeverReadHasNoRoom(): void
    {
        self::assertFalse((new HostingServer('a', 'One', 'one.hosting.test', ServerState::Open, 100, 80))->hasRoom(new \DateTimeImmutable(self::NOW)));
    }

    public function testOnlyNamesUnderOurSuffixAreAccepted(): void
    {
        self::assertTrue(ServerHostName::isOurs('web1.hosting.test', 'hosting.test'));
        foreach (['hosting.test', 'web1.evil.test', 'evilhosting.test', 'web1.hosting.test.evil.com', 'web1.hosting.test:2087', 'https://web1.hosting.test', 'a@web1.hosting.test', "web1.hosting.test\n", 'WEB1.hosting.test', '-a.hosting.test', '.hosting.test', ''] as $name) {
            self::assertFalse(ServerHostName::isOurs($name, 'hosting.test'), $name);
        }
        self::assertFalse(ServerHostName::isOurs('web1.hosting.test', ''), 'no suffix, no servers');
        self::assertFalse(ServerHostName::isOurs('web1.com', 'com'), 'a bare top-level name is not a suffix');
    }

    public function testAReadingOutsideTheBoundsIsRefused(): void
    {
        foreach ([[-1, 5, []], [1, 101, []], [1, 5, ['<b>x</b>']], [1, 5, ["a\n"]], [1, 5, array_fill(0, 201, 'pkg')]] as [$accounts, $disk, $packages]) {
            try {
                new ServerReading($accounts, $disk, $packages);
                self::fail('accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
