<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/** Addresses that prove nothing about who owns a domain, e.g. Paxofi's own (THREAT-MODEL-EXISTING-DOMAINS.md ED-9). */
final readonly class SharedEmails
{
    /** @param list<string> $addresses "name@example.com", or "@example.com" for every address there */
    public function __construct(private array $addresses)
    {
    }

    /** One entry as it is stored, or null when it is neither an address nor "@domain". */
    public static function entry(string $text): ?string
    {
        $entry = strtolower(trim($text));

        $address = str_starts_with($entry, '@') ? 'any' . $entry : $entry;

        return strlen($entry) <= 254 && filter_var($address, FILTER_VALIDATE_EMAIL) !== false ? $entry : null;
    }

    public function isEmpty(): bool
    {
        return $this->addresses === [];
    }

    public function covers(string $email): bool
    {
        $email = strtolower($email);

        return in_array($email, $this->addresses, true) || in_array((string) strrchr($email, '@'), $this->addresses, true);
    }
}
