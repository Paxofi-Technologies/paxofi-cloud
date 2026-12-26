<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Infrastructure\Secrets;

use PaxofiCloud\Infrastructure\Secrets\SealedBox;
use PaxofiCloud\Infrastructure\Secrets\SealedTransferCodes;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-261: sealed in the web tier, opened only by the provider worker, bound to the domain (PV-T128, PV-T129). */
final class SealedTransferCodesTest extends TestCase
{
    private const string CODE = 'Xy9#mK2$pQ';

    public function testTheWebTierSealsButCannotOpenAndTheWorkerOpensForTheSameDomainOnly(): void
    {
        $pair = SealedBox::generateKeyPair();
        $web = new SealedTransferCodes(SealedBox::forSealing($pair['public']));
        $worker = new SealedTransferCodes(SealedBox::forOpening($pair['public'], $pair['secret']));

        $sealed = $web->seal('alice-shop.com', self::CODE);

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{40,700}$/', $sealed, 'fits the column and line shape rules');
        self::assertStringNotContainsString(self::CODE, $sealed);
        self::assertNull($web->open($sealed, 'alice-shop.com'), 'the web tier holds no key that opens it');
        self::assertSame(self::CODE, $worker->open($sealed, 'alice-shop.com'));
        self::assertNull($worker->open($sealed, 'bob-shop.com'), 'PV-T129: bound to its domain');
        self::assertNull($worker->open(($sealed[0] === 'A' ? 'B' : 'A') . substr($sealed, 1), 'alice-shop.com'), 'tampered');
    }

    public function testACodeSealedToAnotherKeyIsRefused(): void
    {
        $ours = SealedBox::generateKeyPair();
        $other = SealedBox::generateKeyPair();
        $sealed = (new SealedTransferCodes(SealedBox::forSealing($other['public'])))->seal('alice-shop.com', self::CODE);

        self::assertNull((new SealedTransferCodes(SealedBox::forOpening($ours['public'], $ours['secret'])))->open($sealed, 'alice-shop.com'));
    }

    public function testTheLongestCodeAndNameStillFitTheColumn(): void
    {
        $pair = SealedBox::generateKeyPair();
        $sealed = (new SealedTransferCodes(SealedBox::forSealing($pair['public'])))->seal(str_repeat('a', 63) . '.' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', 61), str_repeat('~', 64));

        self::assertLessThanOrEqual(600, strlen($sealed));
    }
}
