<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Dns;

use PaxofiCloud\Application\Monitoring\NameServerAnswer;
use PaxofiCloud\Integration\Dns\UdpNameServerProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The DNS questions themselves, against stand-ins on loopback (THREAT-MODEL-SERVICE-STATUS.md SS-17, SS-18; SS-T15, SS-T17). */
final class UdpNameServerProbeTest extends TestCase
{
    private const int TIME = 1_797_084_000;
    private const int BACKUP = 1_797_050_000;
    private const array GOOD = [self::TIME, self::BACKUP];
    private const array ERROR = [null, null];

    /** @var array<string, resource> the stand-ins, by behaviour */
    private array $servers = [];
    private int $port = 0;
    /** @var array<string, int> questions seen, by behaviour and record */
    private array $seen = [];

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            fclose($server);
        }
        $this->servers = [];
    }

    /**
     * @param list<string> $modes
     * @return array{array<string, NameServerAnswer>, float} the answers and the milliseconds taken
     */
    private function ask(array $modes, int $tries = 1): array
    {
        $addresses = [];
        foreach ($modes as $i => $mode) {
            $address = '127.0.0.' . ($i + 2);
            $server = stream_socket_server(sprintf('udp://%s:%d', $address, $this->port), $errno, $error, STREAM_SERVER_BIND);
            self::assertIsResource($server, (string) $error);
            stream_set_blocking($server, false);
            $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
            $this->servers[$mode] = $server;
            $addresses[$mode] = $address;
        }
        $start = hrtime(true);
        $answers = (new UdpNameServerProbe($this->port, $tries, 200, $this->reply(...)))->ask($addresses);

        return [$answers, (hrtime(true) - $start) / 1_000_000];
    }

    private function reply(): void
    {
        foreach ($this->servers as $mode => $server) {
            $from = null;
            while (is_string($question = @stream_socket_recvfrom($server, 4096, 0, $from)) && $question !== '' && is_string($from)) {
                foreach ($this->packets($mode, $question) as $packet) {
                    stream_socket_sendto($server, $packet, 0, $from);
                }
            }
        }
    }

    /** @return list<string> what a server with this behaviour sends back */
    private function packets(string $mode, string $question): array
    {
        $id = substr($question, 0, 2);
        $asked = substr($question, 12);
        $value = (string) (str_contains($asked, 'time') ? self::TIME : self::BACKUP);
        $pointer = "\xC0\x0C";
        $answer = static fn (string $id, int $flags, string $asked, string $name, string $text): string => $id . pack('n5', $flags, 1, 1, 0, 0) . $asked
            . $name . pack('nnNn', 16, 1, 30, strlen($text) + 1) . chr(strlen($text)) . $text;
        $good = $answer($id, 0x8400, $asked, $pointer, $value);
        $times = $this->seen[$mode . $asked] = ($this->seen[$mode . $asked] ?? 0) + 1;

        return match ($mode) {
            'good' => [$good],
            'name in full' => [$answer($id, 0x8400, $asked, substr($asked, 0, -4), $value)],
            'refused' => [$id . pack('n5', 0x8005, 1, 0, 0, 0) . $asked],
            'refused without the question' => [$id . pack('n5', 0x8005, 0, 0, 0, 0)],
            'no such record' => [$id . pack('n5', 0x8400, 1, 0, 0, 0) . $asked],
            'no authority' => [$answer($id, 0x8000, $asked, $pointer, $value)],
            'truncated' => [$answer($id, 0x8600, $asked, $pointer, $value)],
            'text' => [$answer($id, 0x8400, $asked, $pointer, "12\n")],
            'too long a number' => [$answer($id, 0x8400, $asked, $pointer, '1797084000000')],
            'cut short' => [substr($good, 0, -4)],
            'another name' => [$answer($id, 0x8400, $asked, "\x04evil\0", $value)],
            'another type' => [str_replace(pack('nnN', 16, 1, 30), pack('nnN', 1, 1, 30), $good)],
            // Wrong ID, the question sent back, and another question's answer, all before the real one.
            'forged first' => [
                $answer($id ^ "\xFF\xFF", 0x8400, $asked, $pointer, '1'),
                $question,
                $answer($id, 0x8400, str_replace('canary', 'canarx', $asked), $pointer, '1'),
                $good,
            ],
            'garbage' => [random_bytes(3), "\0", str_repeat("\x7F", 600)],
            'second try' => $times < 2 ? [] : [$good],
            default => [],
        };
    }

    /** @return iterable<string, array{string, array{?int, ?int}}> */
    public static function behaviours(): iterable
    {
        foreach (['good', 'name in full', 'forged first'] as $mode) {
            yield $mode => [$mode, self::GOOD];
        }
        foreach (['refused', 'refused without the question', 'no such record', 'no authority', 'truncated', 'text', 'too long a number', 'cut short', 'another name', 'another type'] as $mode) {
            yield $mode => [$mode, self::ERROR];
        }
    }

    /** @param array{?int, ?int} $expected */
    #[DataProvider('behaviours')]
    public function testAnAnswerIsCheckedBeforeItCounts(string $mode, array $expected): void
    {
        [$answers] = $this->ask([$mode]);

        self::assertArrayHasKey($mode, $answers);
        self::assertSame($expected, [$answers[$mode]->canaryAt, $answers[$mode]->backupAt]);
    }

    public function testDeadServersShareOneTimeLimitAndDoNotHoldBackTheOthers(): void
    {
        [$answers, $took] = $this->ask(['good', 'garbage', 'second try', 'silent'], 3);

        self::assertSame(['good', 'second try'], array_keys($answers), 'garbage and silence are no answer');
        self::assertLessThan(190, $answers['good']->milliseconds);
        self::assertGreaterThanOrEqual(190, $answers['second try']->milliseconds);
        self::assertSame(self::GOOD, [$answers['second try']->canaryAt, $answers['second try']->backupAt]);
        self::assertGreaterThanOrEqual(590, $took, 'three tries');
        self::assertLessThan(1_000, $took, 'SS-18: one limit for all servers together');
    }

    public function testAClosedPortIsNoAnswer(): void
    {
        self::assertSame([], (new UdpNameServerProbe(9, 2, 50))->ask(['ns1' => '127.0.0.1']));
    }
}
