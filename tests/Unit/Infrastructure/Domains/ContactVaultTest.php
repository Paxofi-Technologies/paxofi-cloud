<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Infrastructure\Domains;

use PaxofiCloud\Application\Domains\Contacts\DomainContact;
use PaxofiCloud\Infrastructure\Domains\ContactVault;
use PaxofiCloud\Infrastructure\Secrets\InvalidKeyRing;
use PaxofiCloud\Infrastructure\Secrets\KeyRing;
use PaxofiCloud\Infrastructure\Secrets\SecretCipher;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;

/** Registrant contacts are encrypted in the database (THREAT-MODEL-PROVISIONING.md §4.47, PV-390 to PV-392). */
final class ContactVaultTest extends TestCase
{
    private const string CHANGE = 'c1000000000000000000000000000001';
    private const string OTHER = 'c1000000000000000000000000000002';

    /** The database tests set a key for the whole process, and the tests run in any order. */
    protected function setUp(): void
    {
        self::noKeys();
    }

    protected function tearDown(): void
    {
        self::noKeys();
    }

    private static function noKeys(): void
    {
        putenv('CONTACT_DATA_KEYS');
        putenv('CONTACT_DATA_ACTIVE_KEY');
    }

    private static function vault(string $active, ?RecordingLogger $logger = null, string ...$ids): ContactVault
    {
        $keys = [];
        foreach ($ids === [] ? [$active] : $ids as $id) {
            $keys[$id] = hash('sha256', 'test only ' . $id, true);
        }

        return new ContactVault(new SecretCipher(new KeyRing($keys, $active)), $logger);
    }

    private static function contact(?string $company = null): DomainContact
    {
        return DomainContact::stored('Adaézé "Ada" Obi', $company, 'ada@example.ng', '+2348000000000', '1/2 Street', null, 'Ikeja', 'Lagos', '100001', 'NG');
    }

    public function testAContactComesBackWholeAndNothingOfItIsReadable(): void
    {
        foreach ([self::contact(), self::contact('Obi & Sons')] as $contact) {
            $sealed = self::vault('k1')->seal($contact, self::CHANGE);
            self::assertStringStartsWith('v1.k1.', $sealed);
            foreach (['Obi', 'ada@', '234800', 'Ikeja', 'full_name'] as $clear) {
                self::assertStringNotContainsString($clear, $sealed);
                self::assertStringNotContainsString($clear, (string) base64_decode(strtr(substr($sealed, 6), '-_', '+/'), false));
            }
            self::assertTrue($contact->same(self::vault('k1')->open($sealed, self::CHANGE)));
        }
    }

    public function testItOpensOnlyForItsOwnChangeAndTheLogHoldsNoContact(): void
    {
        $logger = new RecordingLogger();
        $vault = self::vault('k1', $logger);
        $sealed = $vault->seal(self::contact(), self::CHANGE);

        self::assertNull($vault->open($sealed, self::OTHER), 'copied to another row');
        self::assertNull($vault->open(substr($sealed, 0, -4) . 'AAAA', self::CHANGE), 'altered');
        self::assertNull($vault->open('ada@example.ng', self::CHANGE), 'not sealed');
        self::assertNull(self::vault('k2', $logger)->open($sealed, self::CHANGE), 'key gone');
        self::assertNull((new ContactVault(null, $logger))->open($sealed, self::CHANGE), 'no keys');
        self::assertCount(5, $logger->records);
        self::assertStringNotContainsString('ada@', (string) json_encode($logger->records));
        self::assertStringContainsString(self::CHANGE, (string) json_encode($logger->records));
    }

    public function testAnOldKeyStillOpensAfterANewOneIsActive(): void
    {
        $sealed = self::vault('k1')->seal(self::contact(), self::CHANGE);
        $both = self::vault('k2', null, 'k1', 'k2');
        self::assertTrue(self::contact()->same($both->open($sealed, self::CHANGE)));
        self::assertStringStartsWith('v1.k2.', $both->seal(self::contact(), self::CHANGE));
    }

    public function testWithoutKeysNothingIsStoredAndHalfASettingIsAnError(): void
    {
        $vault = ContactVault::fromProcessEnvironment();
        self::assertFalse($vault->isOpen());
        try {
            $vault->seal(self::contact(), self::CHANGE);
            self::fail('sealed without a key');
        } catch (\LogicException) {
        }
        putenv('CONTACT_DATA_KEYS=k1:' . base64_encode(str_repeat('k', 32)));
        putenv('CONTACT_DATA_ACTIVE_KEY=k1');
        self::assertTrue(ContactVault::fromProcessEnvironment()->isOpen());
        putenv('CONTACT_DATA_ACTIVE_KEY');
        $this->expectException(InvalidKeyRing::class);
        ContactVault::fromProcessEnvironment();
    }
}
