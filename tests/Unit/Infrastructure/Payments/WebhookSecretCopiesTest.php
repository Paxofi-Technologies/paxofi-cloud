<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Infrastructure\Payments;

use PaxofiCloud\Domain\Payments\GatewayMode;
use PaxofiCloud\Infrastructure\Payments\WebhookSecretCopies;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryCredentialVault;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PAYMENTS.md WK-3, WK-4, WK-8. */
final class WebhookSecretCopiesTest extends TestCase
{
    /** Assembled from parts so no key-shaped literal sits in the repository (push protection). */
    private const string BODY = '0a1b2c3d' . '4e5f6a7b' . '0a1b2c3d' . '4e5f6a7b';
    private const string SIGNING = 'whsec_' . self::BODY;
    private const string HASH = 'hash-' . self::BODY;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
    }

    /** @param array<string, string> $entries */
    private function copies(array $entries, InMemoryCredentialVault $target): WebhookSecretCopies
    {
        return new WebhookSecretCopies('staging', GatewayMode::Test, new StaticCredentialSource($entries), $target, new FixedClock(new \DateTimeImmutable('2026-12-29T12:00:00Z')), $this->logger);
    }

    /** @return array<string, string> */
    private static function entries(string $signing = self::SIGNING): array
    {
        return [
            'paystack-staging' => json_encode(['secret_key' => 'rk_test_' . self::BODY, 'webhook_signing_secret' => $signing], JSON_THROW_ON_ERROR),
            'flutterwave-staging' => json_encode(['secret_key' => 'FLWSECK_TEST-' . self::BODY . '-X', 'webhook_secret_hash' => self::HASH], JSON_THROW_ON_ERROR),
        ];
    }

    public function testOnlyTheWebhookSecretsAreCopiedAndOnlyOnce(): void
    {
        $target = new InMemoryCredentialVault();
        self::assertSame(2, $this->copies(self::entries(), $target)->runOnce());
        self::assertSame(['paystack-staging' => self::SIGNING, 'flutterwave-staging' => self::HASH], $target->saved, 'WK-1: never the gateway key');
        self::assertSame(0, $this->copies(self::entries(), $target)->runOnce(), 'nothing changed, nothing written');
        self::assertStringNotContainsString(self::BODY, serialize($this->logger->records));
    }

    public function testAChangedOrUnreadableCopyIsWrittenAgain(): void
    {
        $target = new InMemoryCredentialVault();
        $this->copies(self::entries(), $target)->runOnce();
        $new = 'whsec_' . strrev(self::BODY);
        self::assertSame(1, $this->copies(self::entries($new), $target)->runOnce());
        self::assertSame($new, $target->saved['paystack-staging']);

        $target->unreadable = true;
        self::assertSame(1, $this->copies(['flutterwave-staging' => self::entries()['flutterwave-staging']], $target)->runOnce(), 'a new ring');
    }

    public function testTheOldTestKeyAndUnusableEntriesGetNoCopyAndStopNothing(): void
    {
        $target = new InMemoryCredentialVault();
        self::assertSame(0, $this->copies(['paystack-staging' => json_encode(['secret_key' => 'sk_test_' . self::BODY], JSON_THROW_ON_ERROR)], $target)->runOnce(), 'WK-8');
        self::assertSame(0, $this->copies([], $target)->runOnce());
        self::assertSame([], $this->logger->records);

        $entries = self::entries();
        $entries['paystack-staging'] = '{not json';
        self::assertSame(1, $this->copies($entries, $target)->runOnce(), 'the other gateway still gets its copy');
        self::assertArrayNotHasKey('paystack-staging', $target->saved);
        self::assertCount(2, $this->logger->records);
    }
}
