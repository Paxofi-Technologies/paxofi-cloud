<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Domains\Contacts\DomainContact;
use PaxofiCloud\Infrastructure\Secrets\DecryptionFailed;
use PaxofiCloud\Infrastructure\Secrets\KeyRing;
use PaxofiCloud\Infrastructure\Secrets\SecretCipher;

/**
 * Seals registrant contacts for the database (THREAT-MODEL-PROVISIONING.md
 * PV-390 to PV-392). The change id is the associated data, so a sealed
 * contact opens only as the contact of the change it was written for. The
 * key ring is its own: held by `php` and `provider-worker`, and never the
 * provider key ring.
 */
final readonly class ContactVault
{
    public function __construct(private ?SecretCipher $cipher, private ?Logger $logger = null)
    {
    }

    /** The key ring comes from the process environment at use, never the config cache. None set: closed. */
    public static function fromProcessEnvironment(?Logger $logger = null): self
    {
        $ring = KeyRing::fromNamedProcessEnvironment('CONTACT_DATA_KEYS', 'CONTACT_DATA_ACTIVE_KEY');

        return new self($ring === null ? null : new SecretCipher($ring), $logger);
    }

    /** PV-391: with no key ring a change is not offered. */
    public function isOpen(): bool
    {
        return $this->cipher !== null;
    }

    public function seal(DomainContact $contact, string $changeId): string
    {
        if ($this->cipher === null) {
            throw new \LogicException('CONTACT_DATA_KEYS and CONTACT_DATA_ACTIVE_KEY must be set to store a contact.');
        }

        return $this->cipher->encrypt(json_encode($contact->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), self::binding($changeId));
    }

    /** Null, and a log line with the change id only, when it does not open (PV-391). */
    public function open(string $sealed, string $changeId): ?DomainContact
    {
        try {
            if ($this->cipher === null) {
                throw new DecryptionFailed('No contact data key ring.');
            }
            $fields = json_decode($this->cipher->decrypt($sealed, self::binding($changeId)), true, 2, JSON_THROW_ON_ERROR);
            if (!is_array($fields)) {
                throw new DecryptionFailed('Not a contact.');
            }

            return DomainContact::stored(
                self::text($fields, 'full_name'),
                self::optional($fields, 'company'),
                self::text($fields, 'email'),
                self::text($fields, 'phone'),
                self::text($fields, 'address_line1'),
                self::optional($fields, 'address_line2'),
                self::text($fields, 'city'),
                self::text($fields, 'region'),
                self::text($fields, 'postcode'),
                self::text($fields, 'country'),
            );
        } catch (DecryptionFailed | \JsonException $e) {
            $this->logger?->error('domain_contacts.contact_unreadable', ['change' => $changeId, 'error' => $e::class]);

            return null;
        }
    }

    private static function binding(string $changeId): string
    {
        return 'domain_registrant_contacts:' . $changeId;
    }

    /** @param array<array-key, mixed> $fields */
    private static function text(array $fields, string $key): string
    {
        $value = $fields[$key] ?? null;

        return is_string($value) ? $value : throw new DecryptionFailed('Not a contact.');
    }

    /** @param array<array-key, mixed> $fields */
    private static function optional(array $fields, string $key): ?string
    {
        return ($fields[$key] ?? null) === null ? null : self::text($fields, $key);
    }
}
