<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Infrastructure\Logging;

use Paxofi\Core\Logging\StreamLogger;
use PaxofiCloud\Infrastructure\Logging\RedactingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-IDENTITY T-40, T-41: no secret and no email address reaches a log line, whoever logs it. */
final class LogRedactionTest extends TestCase
{
    /** @param array<string, mixed> $context */
    private static function line(string $message, array $context = []): string
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertNotFalse($stream);
        (new RedactingLogger(new StreamLogger($stream)))->error($message, $context);
        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    /** @return iterable<string, array{string, string}> */
    public static function secrets(): iterable
    {
        yield 'email' => ["Duplicate entry 'ada.love+1@mail.example.co.uk' for key", 'ada.love'];
        yield 'our token' => ['Bad link #' . 'aZ3' . str_repeat('bC_d-', 8), 'aZ3bC'];
        yield 'bearer' => ['Authorization: Bearer abcdef.12345.zz', 'abcdef'];
        yield 'basic' => ['Authorization: Basic ' . base64_encode('a user:a password'), base64_encode('a user')];
        yield 'paystack' => ['key ' . 'sk' . '_live_' . str_repeat('a', 32), str_repeat('a', 32)];
        yield 'flutterwave' => ['key ' . 'FLWSECK' . '_TEST-' . str_repeat('b', 32) . '-X', str_repeat('b', 32)];
        yield 'authenticator' => ['otpauth://totp/x?secret=' . str_repeat('C', 32), str_repeat('C', 32)];
        yield 'url' => ['mysql://root:hunter2@db/x', 'hunter2'];
    }

    #[DataProvider('secrets')]
    public function testSecretsAreRemovedByShapeWhereverTheyAre(string $text, string $secret): void
    {
        foreach ([self::line($text), self::line('x', ['message' => $text]), self::line('x', ['a' => ['b' => [$text]]]), self::line('x', [$text => 1])] as $line) {
            self::assertStringNotContainsString($secret, $line);
            self::assertStringContainsString('[', $line);
        }
    }

    public function testSecretsAreRemovedByName(): void
    {
        foreach (['password', 'new_password', 'token', 'csrf_token', 'Cookie', 'authorization', 'client_secret', 'api_key', 'apikey', 'auth_code', 'recovery_codes', 'session_id', 'totp'] as $field) {
            $line = self::line('x', ['deep' => [$field => 'hunter2'], $field => ['hunter2']]);
            self::assertStringNotContainsString('hunter2', $line, $field);
        }
    }

    public function testWhatHelpsStaffStays(): void
    {
        $context = [
            'code' => 'dns_refused', 'order' => str_repeat('a1', 16), 'request_id' => '79cffb87-724a4f15-d9925730-1f73e8f5', 'hash' => hash('sha256', 'x'), 'count' => 3, 'ok' => true, 'none' => null, 'rate' => 1.5,
            'trace' => '#0 /app/src/Infrastructure/Hosting/MysqlHostingClosureStore.php(40): PaxofiCloud\\Infrastructure\\Hosting\\MysqlHostingClosureStore->find()',
            'list' => ['a', 'b'],
        ];
        $written = json_decode(self::line('order.failed', $context), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($written);
        self::assertSame(['order.failed', $context], [$written['message'], $written['context']]);
    }

    public function testBytesThatAreNotTextDoNotLoseTheLine(): void
    {
        self::assertStringContainsString('Incorrect string', self::line("Incorrect string \xff\xfe", ['value' => "\xff"]));
    }

    public function testANewlineCannotStartALineOfItsOwn(): void
    {
        self::assertSame(1, substr_count(self::line("a\n{\"level\":\"ERROR\"}", ['agent' => "x\r\ny"]), "\n"));
    }
}
