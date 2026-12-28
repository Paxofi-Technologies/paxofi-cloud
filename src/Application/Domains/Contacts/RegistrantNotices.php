<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Contacts;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;

/**
 * Tells a domain's owner contacts that a change of the contact was asked for
 * (THREAT-MODEL-PROVISIONING.md PV-388): the address it replaces and the new
 * one. They may have no account here, so the email names the domain only,
 * never the account or who asked. Best effort: a failure is logged without
 * the address and never undoes the change.
 */
final readonly class RegistrantNotices
{
    public function __construct(private EmailOutbox $outbox, private Logger $logger)
    {
    }

    /** @param ?string $ownerEmail the account owner's address, who is told as the owner (PV-387) */
    public function changeRequested(string $domain, ?string $previous, string $new, ?string $ownerEmail): void
    {
        if ($previous !== null && !self::same($previous, $ownerEmail)) {
            $this->send($previous, 'current', $domain);
        }
        if (!self::same($new, $previous) && !self::same($new, $ownerEmail)) {
            $this->send($new, 'new', $domain);
        }
    }

    private function send(string $address, string $to, string $domain): void
    {
        try {
            $this->outbox->enqueue(new EmailAddress($address), EmailTemplates::DOMAIN_CONTACT_NOTICE, ['name' => '', 'domain' => $domain, 'to' => $to]);
        } catch (\Throwable $e) {
            $this->logger->error('notify.enqueue_failed', ['kind' => 'domain_contact_' . $to, 'error' => $e::class]);
        }
    }

    private static function same(string $a, ?string $b): bool
    {
        return $b !== null && strcasecmp($a, $b) === 0;
    }
}
