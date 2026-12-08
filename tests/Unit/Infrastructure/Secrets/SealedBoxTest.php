<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Infrastructure\Secrets;

use PaxofiCloud\Infrastructure\Secrets\SealedBox;
use PHPUnit\Framework\TestCase;

/** PC-1, PC-T2: the web tier seals with the public key and cannot open anything. */
final class SealedBoxTest extends TestCase
{
    public function testOnlyTheSecretKeyOpens(): void
    {
        $pair = SealedBox::generateKeyPair();
        $sealed = SealedBox::forSealing($pair['public'])->seal('top secret');

        self::assertStringNotContainsString('top secret', $sealed);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{64,}$/', $sealed, 'fits the intake CHECK');
        self::assertSame('top secret', SealedBox::forOpening($pair['public'], $pair['secret'])->open($sealed));
    }

    public function testThePublicHalfCannotOpen(): void
    {
        $pair = SealedBox::generateKeyPair();
        $box = SealedBox::forSealing($pair['public']);

        $this->expectException(\LogicException::class);
        $box->open($box->seal('x'));
    }

    public function testAnotherKeyOrATamperedBoxFails(): void
    {
        $ours = SealedBox::generateKeyPair();
        $theirs = SealedBox::generateKeyPair();
        $opener = SealedBox::forOpening($ours['public'], $ours['secret']);

        $sealed = SealedBox::forSealing($ours['public'])->seal('x');
        $bad = [
            SealedBox::forSealing($theirs['public'])->seal('x'),
            self::flipBit($sealed, 0),   // the ephemeral public key
            self::flipBit($sealed, -1),  // the authentication tag / ciphertext
        ];
        foreach ($bad as $box) {
            self::assertNotSame($sealed, $box);
            try {
                $opener->open($box);
                self::fail('foreign or altered box opened');
            } catch (\UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Changes exactly one bit of one byte, so the box always differs. Overwriting
     * characters with a fixed value (the old test wrote "AA") is a no-op whenever
     * the box already ended that way: 57 times in 20,000 seals, about once in 350 runs.
     */
    private static function flipBit(string $sealed, int $offset): string
    {
        $raw = sodium_base642bin($sealed, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $index = $offset < 0 ? strlen($raw) + $offset : $offset;
        $raw[$index] = chr(ord($raw[$index]) ^ 0x01);

        return sodium_bin2base64($raw, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    public function testMismatchedKeysAreRefusedAtStartup(): void
    {
        $a = SealedBox::generateKeyPair();
        $b = SealedBox::generateKeyPair();

        $this->expectException(\InvalidArgumentException::class);
        SealedBox::forOpening($a['public'], $b['secret']);
    }

    public function testDebugOutputHoldsNoKey(): void
    {
        $pair = SealedBox::generateKeyPair();

        self::assertSame(['canOpen' => true], SealedBox::forOpening($pair['public'], $pair['secret'])->__debugInfo());
    }
}
