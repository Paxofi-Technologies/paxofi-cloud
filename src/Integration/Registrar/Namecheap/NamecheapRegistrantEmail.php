<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Namecheap;

use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;

/**
 * The registrant's email from a `domains.getContacts` reply, read under the
 * NC-4 rules of NamecheapReply (THREAT-MODEL-EXISTING-DOMAINS.md ED-1). With
 * domain privacy the reply holds a second, masked set of contacts inside
 * another element, so only DomainContactsResult/Registrant/EmailAddress
 * counts. Nothing else in the reply is kept.
 */
final readonly class NamecheapRegistrantEmail
{
    private const array PATH = ['DomainContactsResult', 'Registrant', 'EmailAddress'];

    /** @param list<string> $errors error numbers ('unknown' for one that is not a number) */
    private function __construct(public array $errors, public ?string $domain, #[\SensitiveParameter] public ?string $email)
    {
    }

    /** @throws MalformedProviderResponse */
    public static function parse(#[\SensitiveParameter] string $xml): self
    {
        if ($xml === '' || preg_match('/<!(DOCTYPE|ENTITY)/i', $xml) === 1) {
            throw new MalformedProviderResponse('Namecheap reply is empty or declares a DOCTYPE or entity.');
        }
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new \XMLReader();
        try {
            if (!$reader->XML($xml, null, LIBXML_NONET)) {
                throw new MalformedProviderResponse('Namecheap reply could not be opened.');
            }
            $status = null;
            $errors = [];
            $domain = null;
            $emails = [];
            /** @var array<int, string> $path element names by depth */
            $path = [];
            while ($reader->read()) {
                if ($reader->nodeType === \XMLReader::DOC_TYPE || $reader->depth > NamecheapReply::MAX_DEPTH) {
                    throw new MalformedProviderResponse('Namecheap reply has a DOCTYPE or is nested too deeply.');
                }
                if ($reader->nodeType !== \XMLReader::ELEMENT) {
                    continue;
                }
                $path = array_slice($path, 0, $reader->depth);
                $path[] = $reader->localName;
                if ($reader->localName === 'ApiResponse') {
                    $status = $reader->getAttribute('Status');
                } elseif ($reader->localName === 'Error') {
                    $number = $reader->getAttribute('Number');
                    $errors[] = is_string($number) && preg_match('/^[0-9]{1,10}$/', $number) === 1 ? $number : 'unknown';
                } elseif ($reader->localName === 'DomainContactsResult' && $domain === null) {
                    $domain = strtolower((string) $reader->getAttribute('Domain'));
                } elseif (array_slice($path, -3) === self::PATH) {
                    $emails[] = trim($reader->readString());
                }
            }
            if (libxml_get_errors() !== []) {
                throw new MalformedProviderResponse('Namecheap reply is not well-formed XML.');
            }
            if ($status === 'ERROR') {
                return new self($errors === [] ? ['unknown'] : $errors, null, null);
            }
            if ($status !== 'OK') {
                throw new MalformedProviderResponse('Namecheap reply has no OK status.');
            }

            return new self([], $domain, count($emails) === 1 && $emails[0] !== '' ? $emails[0] : null);
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
