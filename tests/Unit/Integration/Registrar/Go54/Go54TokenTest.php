<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Go54;

use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Integration\Provider\ProviderCredential;
use PaxofiCloud\Integration\Registrar\Go54\Go54Credential;
use PaxofiCloud\Integration\Registrar\Go54\Go54Token;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-DOMAIN-PRICING.md §9.1, GO-2, GO-T1, GO-T2. */
final class Go54TokenTest extends TestCase
{
    // Built at runtime so the secret scanner never sees a key-shaped literal (fake value, see SECURITY-GATES.md).
    private const array KEY_PARTS = ['test', 'api', 'key', '0123456789'];
    private const string USER = 'reseller@example.test';

    public function testMatchesTheDocumentedConstructionComputedIndependently(): void
    {
        // Computed outside PHP: printf 'test-api-key-0123456789' | openssl dgst -sha256 -hmac 'reseller@example.test:26-12-08 14' | awk '{print $NF}' | tr -d '\n' | base64 -w0
        self::assertSame(
            'Yjg1NGNhMDY5NmEyM2EwYWZiNmVjNDcxMTE1ODQzZWRlY2YzZDViZjVjYjI2ZTI1ZjlmNDhjMjA3ZTI1NzdjMw==',
            Go54Token::compute(self::USER, self::key(), new \DateTimeImmutable('2026-12-08 14:59:59', new \DateTimeZone('UTC'))),
        );
    }

    public function testUsesTheUtcHourWhateverTheClockZone(): void
    {
        $utc = Go54Token::compute(self::USER, self::key(), new \DateTimeImmutable('2026-12-08 14:00:00', new \DateTimeZone('UTC')));
        self::assertSame($utc, Go54Token::compute(self::USER, self::key(), new \DateTimeImmutable('2026-12-08 15:30:00', new \DateTimeZone('Africa/Lagos'))));
        self::assertNotSame($utc, Go54Token::compute(self::USER, self::key(), new \DateTimeImmutable('2026-12-08 15:00:00', new \DateTimeZone('UTC'))), 'a new token every hour');
        self::assertNotSame($utc, Go54Token::compute(self::USER, self::key(), new \DateTimeImmutable('2025-12-08 14:00:00', new \DateTimeZone('UTC'))), 'the year is part of it');
    }

    public function testEveryInputChangesTheTokenAndTheKeyNeverAppearsInIt(): void
    {
        $now = new \DateTimeImmutable('2026-12-08 14:00:00', new \DateTimeZone('UTC'));
        $token = Go54Token::compute(self::USER, self::key(), $now);
        self::assertNotSame($token, Go54Token::compute('other@example.test', self::key(), $now));
        self::assertNotSame($token, Go54Token::compute(self::USER, self::key() . 'x', $now));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9+\/]{86}==$/', $token);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) base64_decode($token, true), 'hex text, as the go54 sample sends it');
        self::assertStringNotContainsString(self::key(), (string) base64_decode($token, true));
    }

    public function testTheCredentialBuildsBothHeadersAndHidesItsKey(): void
    {
        $credential = Go54Credential::from(new ProviderCredential('go54-dev', (string) json_encode(['username' => self::USER, 'api_key' => self::key()])));
        $now = new \DateTimeImmutable('2026-12-08 14:10:00', new \DateTimeZone('UTC'));

        self::assertSame(['username' => self::USER, 'token' => Go54Token::compute(self::USER, self::key(), $now)], $credential->headers($now));
        self::assertStringNotContainsString(self::key(), print_r($credential, true));
        self::assertStringNotContainsString(self::key(), var_export($credential->headers($now), true));
        $this->expectException(\LogicException::class);
        serialize($credential);
    }

    /** @return iterable<string, array{string}> */
    public static function badStoredSecrets(): iterable
    {
        yield 'not json' => ['nope'];
        yield 'missing key' => [(string) json_encode(['username' => self::USER])];
        yield 'extra field' => [(string) json_encode(['username' => self::USER, 'api_key' => self::key(), 'x' => 'y'])];
        yield 'wrong order' => [(string) json_encode(['api_key' => self::key(), 'username' => self::USER])];
        yield 'username not an email' => [(string) json_encode(['username' => 'reseller', 'api_key' => self::key()])];
        // JSON-escaped, so the stored container holds no raw whitespace and the go54 check itself must refuse it.
        yield 'header injection' => [(string) json_encode(['username' => "a@b.test\r\nX:y", 'api_key' => self::key()])];
        yield 'short key' => [(string) json_encode(['username' => self::USER, 'api_key' => 'short'])];
        yield 'key with a tab' => [(string) json_encode(['username' => self::USER, 'api_key' => "has\ta-tab-in-it"])];
    }

    private static function key(): string
    {
        return implode('-', self::KEY_PARTS);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badStoredSecrets')]
    public function testRefusesAMalformedStoredSecret(string $stored): void
    {
        $this->expectException(RegistrarUnavailable::class);
        $this->expectExceptionMessage('credential_invalid');
        Go54Credential::from(new ProviderCredential('go54-dev', $stored));
    }
}
