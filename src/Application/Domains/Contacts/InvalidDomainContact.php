<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Contacts;

/** PV-324: a contact that breaks the checkout rules; one plain message per field, never the value. */
final class InvalidDomainContact extends \RuntimeException
{
    /** @param array<string, string> $errors field => message */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('The contact is invalid.');
    }
}
