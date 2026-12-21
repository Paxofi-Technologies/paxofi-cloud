<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Contacts;

use PaxofiCloud\Application\Domains\Contacts\DomainContact;
use PaxofiCloud\Application\Domains\Contacts\InvalidDomainContact;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PHPUnit\Framework\TestCase;

/** PV-324: a new contact is checked like the invoice bill-to, plus an email address. */
final class DomainContactTest extends TestCase
{
    /** @return array<string, string> */
    public static function valid(): array
    {
        return [
            'full_name' => 'Ada Obi', 'company' => 'Obi Ventures', 'email' => 'ada@Example.NG', 'phone' => '+2348012345678',
            'address_line1' => '12 Marina Road', 'address_line2' => 'Floor 3', 'city' => 'Lagos', 'region' => 'Lagos', 'postcode' => '101001', 'country' => 'NG',
        ];
    }

    /**
     * @param array<array-key, mixed> $input
     * @return array<string, string>
     */
    private static function errors(array $input): array
    {
        try {
            DomainContact::fromInput($input);
        } catch (InvalidDomainContact $e) {
            return $e->errors;
        }
        self::fail('The contact was accepted.');
    }

    /**
     * @param array<string, string> $errors
     * @return list<string>
     */
    private static function sortedKeys(array $errors): array
    {
        $keys = array_keys($errors);
        sort($keys);

        return $keys;
    }

    public function testAValidContactIsKeptWithTheEmailDomainLowerCased(): void
    {
        $contact = DomainContact::fromInput(self::valid());

        self::assertSame('ada@example.ng', $contact->email);
        self::assertSame(['Ada Obi', 'Obi Ventures', '101001', 'NG'], [$contact->fullName, $contact->company, $contact->postcode, $contact->country]);
        $registrant = Registrant::fromContact($contact);
        self::assertNotNull($registrant);
        self::assertSame(['Ada', 'Obi', '234', '8012345678', 'ada@example.ng'], [$registrant->firstName, $registrant->lastName, $registrant->phoneCountryCode, $registrant->phoneNumber, $registrant->email]);
    }

    public function testOptionalFieldsMayBeLeftOut(): void
    {
        $input = self::valid();
        unset($input['company'], $input['address_line2']);

        $contact = DomainContact::fromInput($input);
        self::assertNull($contact->company);
        self::assertNull($contact->addressLine2);
    }

    public function testEachBadFieldGetsItsOwnPlainMessage(): void
    {
        $errors = self::errors(['email' => 'not-an-address', 'phone' => '08012345678', 'postcode' => '', 'country' => 'XX', 'full_name' => 'Ada <b>', 'city' => str_repeat('a', 81)] + self::valid());

        self::assertSame(['city', 'country', 'email', 'full_name', 'phone', 'postcode'], self::sortedKeys($errors));
        self::assertSame('Required.', $errors['postcode'], 'PV-79, PV-88: every registrar needs a postcode');
        self::assertSame(['form' => 'Unexpected fields.'], self::errors(['tin' => 'X'] + self::valid()));
        self::assertSame('Required.', self::errors(array_diff_key(self::valid(), ['email' => true]))['email']);
    }

    public function testAnEmailChangeIsToldApartWithoutCaringAboutTheDomainsCase(): void
    {
        $a = DomainContact::fromInput(self::valid());
        $b = DomainContact::fromInput(['email' => 'ADA@example.ng'] + self::valid());
        $c = DomainContact::fromInput(['email' => 'ada@EXAMPLE.ng', 'city' => 'Ikeja'] + self::valid());

        self::assertTrue($a->emailDiffers(null));
        self::assertFalse($a->emailDiffers($c));
        self::assertFalse($a->same($c));
        self::assertTrue($a->same(DomainContact::fromInput(self::valid())));
        self::assertFalse($a->emailDiffers($b), 'compared without case: registrars treat it as one address');
    }
}
