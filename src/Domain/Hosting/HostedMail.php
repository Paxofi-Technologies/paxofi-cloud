<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Hosting;

use PaxofiCloud\Domain\Dns\EmailSetup;

/**
 * What other mail servers need to see in a domain's DNS before they trust
 * email sent from its hosting (THREAT-MODEL-HOSTING.md HO-79). The server's
 * answer is untrusted input, so nothing outside these forms is accepted.
 */
final readonly class HostedMail
{
    /** cPanel signs with this one name for every domain. */
    public const string KEY_NAME = 'default._domainkey';

    /**
     * @param string $sender the public IPv4 address the server sends from
     * @param ?string $key the public signing key as its TXT record, or null when the server has none
     */
    public function __construct(public string $sender, public ?string $key)
    {
        if (!HostingUsage::isPublicAddress($sender)) {
            throw new \InvalidArgumentException('The server gave no public IPv4 address to send from.');
        }
        if ($key !== null && preg_match(EmailSetup::DKIM_KEY, $key) !== 1) {
            throw new \InvalidArgumentException('The server gave no signing key.');
        }
    }

    /** What the sender rule (SPF) must contain. */
    public function senderTerm(): string
    {
        return 'ip4:' . $this->sender;
    }

    /** The rule for a domain that has none yet. */
    public function senderRule(): string
    {
        return 'v=spf1 ' . $this->senderTerm() . ' ~all';
    }
}
