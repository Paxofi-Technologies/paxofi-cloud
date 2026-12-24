<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Dns;

use PaxofiCloud\Application\Contracts\NameServerProbe;
use PaxofiCloud\Application\Monitoring\NameServerAnswer;

/**
 * Asks our name servers for the two records of the test zone over UDP
 * (THREAT-MODEL-SERVICE-STATUS.md SS-14 to SS-18). Every question has its own
 * connected socket and random ID, all go out together, and one time limit
 * covers them all. Answers are untrusted: a packet that does not match its
 * question is ignored, and only a number is kept from one that does.
 */
final readonly class UdpNameServerProbe implements NameServerProbe
{
    public const string ZONE = 'dns-canary.paxoficloud.com';
    private const int MAX_PACKET = 4_096;
    private const int TYPE_TXT = 16;
    private const int CLASS_IN = 1;

    /** @param (\Closure(): void)|null $afterSend runs after each round of questions; tests answer from it */
    public function __construct(
        private int $port = 53,
        private int $tries = 3,
        private int $tryMilliseconds = 1_000,
        private ?\Closure $afterSend = null,
    ) {
    }

    public function ask(array $addresses): array
    {
        $start = hrtime(true);
        $elapsed = static fn (): int => (int) ((hrtime(true) - $start) / 1_000_000);
        $sockets = [];
        $packets = [];
        foreach ($addresses as $key => $address) {
            foreach (['time', 'backup'] as $record) {
                $socket = @stream_socket_client(sprintf('udp://%s:%d', $address, $this->port), timeout: 1.0);
                if ($socket !== false) {
                    stream_set_blocking($socket, false);
                    $sockets[$key . '/' . $record] = $socket;
                    $packets[$key . '/' . $record] = self::question($record . '.' . self::ZONE);
                }
            }
        }
        $values = [];
        $took = [];
        for ($try = 1; $try <= $this->tries && $sockets !== []; $try++) {
            foreach ($sockets as $id => $socket) {
                @stream_socket_sendto($socket, $packets[$id]);
            }
            if ($this->afterSend !== null) {
                ($this->afterSend)();
            }
            while ($sockets !== [] && ($left = $try * $this->tryMilliseconds - $elapsed()) > 0) {
                $ready = $sockets;
                $write = $except = null;
                if (!@stream_select($ready, $write, $except, intdiv($left, 1_000), ($left % 1_000) * 1_000)) {
                    break;
                }
                $progress = false;
                foreach ($ready as $id => $socket) {
                    $reply = @stream_socket_recvfrom($socket, self::MAX_PACKET);
                    if (!is_string($reply) || $reply === '') {
                        continue; // the host refused the packet; ask again on the next try
                    }
                    $progress = true;
                    $value = self::answer($packets[$id], $reply);
                    if ($value === null) {
                        continue; // not an answer to this question
                    }
                    $values[$id] = $value;
                    [$key] = explode('/', $id);
                    $took[$key] = $elapsed();
                    fclose($socket);
                    unset($sockets[$id]);
                }
                if (!$progress) {
                    usleep(10_000);
                }
            }
        }
        foreach ($sockets as $socket) {
            fclose($socket);
        }
        $answers = [];
        foreach (array_keys($addresses) as $key) {
            // The time decides whether the server is up; a missing backup value only leaves the backup unknown.
            if (isset($values[$key . '/time'])) {
                $time = $values[$key . '/time'];
                $backup = $values[$key . '/backup'] ?? false;
                $answers[$key] = new NameServerAnswer($time === false ? null : $time, $backup === false ? null : $backup, $took[$key]);
            }
        }

        return $answers;
    }

    private static function question(string $name): string
    {
        $labels = '';
        foreach (explode('.', $name) as $label) {
            $labels .= chr(strlen($label)) . $label;
        }

        // A random ID, no flags (recursion is not wanted), one question.
        return random_bytes(2) . pack('n5', 0, 1, 0, 0, 0) . $labels . "\0" . pack('n2', self::TYPE_TXT, self::CLASS_IN);
    }

    /** @return int|false|null the number in the record, false for an error or unusable answer, null for a packet that is not an answer to this question */
    private static function answer(string $question, string $reply): int|false|null
    {
        $asked = substr($question, 12);
        $end = 12 + strlen($asked);
        if (strlen($reply) < 12 || !str_starts_with($reply, substr($question, 0, 2)) || (ord($reply[2]) & 0x80) === 0) {
            return null;
        }
        $count = ord($reply[4]) << 8 | ord($reply[5]);
        // An error answer may leave the question out; any question it does carry must be ours.
        if ($count > 1 || ($count === 1 && strcasecmp(substr($reply, 12, strlen($asked)), $asked) !== 0)) {
            return null;
        }
        $authoritative = (ord($reply[2]) & 0x04) !== 0;
        $truncated = (ord($reply[2]) & 0x02) !== 0;
        if ($count === 0 || (ord($reply[3]) & 0x0F) !== 0 || !$authoritative || $truncated) {
            return false;
        }
        // The answer's name must be a pointer to the question or the name itself.
        $name = substr($asked, 0, -4);
        if (substr($reply, $end, 2) === "\xC0\x0C") {
            $at = $end + 2;
        } elseif (strcasecmp(substr($reply, $end, strlen($name)), $name) === 0) {
            $at = $end + strlen($name);
        } else {
            return false;
        }
        // Type, class, TTL (4 bytes), data length, then one string: its length and its characters.
        $record = substr($reply, $at, 11);
        if (strlen($record) !== 11 || !str_starts_with($record, pack('n2', self::TYPE_TXT, self::CLASS_IN))) {
            return false;
        }
        $length = ord($record[10]);
        $text = substr($reply, $at + 11, $length);
        if ((ord($record[8]) << 8 | ord($record[9])) !== $length + 1 || strlen($text) !== $length || preg_match('/^\d{1,12}$/D', $text) !== 1) {
            return false;
        }

        return (int) $text;
    }
}
