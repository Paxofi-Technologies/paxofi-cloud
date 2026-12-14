<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Namecheap;

use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;

/**
 * A Namecheap reply that lists items, such as `whoisguard.getList`
 * (THREAT-MODEL-PROVISIONING.md PV-132), read under the same NC-4 rules as
 * NamecheapReply: stream reader, no network, no entities, DOCTYPE refused,
 * depth capped. Only `ApiResponse@Status`, `Error@Number`, the requested
 * attributes of each item element and `Paging/TotalItems` are kept.
 */
final readonly class NamecheapItems
{
    public const int MAX_ITEMS = 100;
    private const int MAX_ATTRIBUTE_LENGTH = 255;

    /**
     * @param list<string> $errors error numbers ('unknown' for one that is not a number)
     * @param list<array<string, string>> $items the requested attributes of each item
     * @param ?int $total Paging/TotalItems when it is a plain number
     */
    private function __construct(public bool $ok, public array $errors, public array $items, public ?int $total)
    {
    }

    /**
     * @param list<string> $attributes the item element's attributes to keep
     * @throws MalformedProviderResponse
     */
    public static function parse(string $xml, string $itemElement, array $attributes): self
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
            $items = [];
            $total = null;
            while ($reader->read()) {
                if ($reader->nodeType === \XMLReader::DOC_TYPE || $reader->depth > NamecheapReply::MAX_DEPTH) {
                    throw new MalformedProviderResponse('Namecheap reply has a DOCTYPE or is nested too deeply.');
                }
                if ($reader->nodeType !== \XMLReader::ELEMENT) {
                    continue;
                }
                if ($reader->localName === 'ApiResponse') {
                    $status = $reader->getAttribute('Status');
                } elseif ($reader->localName === 'Error') {
                    $number = $reader->getAttribute('Number');
                    $errors[] = is_string($number) && preg_match('/^[0-9]{1,10}$/', $number) === 1 ? $number : 'unknown';
                } elseif ($reader->localName === $itemElement) {
                    if (count($items) >= self::MAX_ITEMS) {
                        throw new MalformedProviderResponse('Namecheap reply lists more items than a page can hold.');
                    }
                    $item = [];
                    foreach ($attributes as $name) {
                        $value = $reader->getAttribute($name);
                        if (is_string($value) && strlen($value) <= self::MAX_ATTRIBUTE_LENGTH) {
                            $item[$name] = $value;
                        }
                    }
                    $items[] = $item;
                } elseif ($reader->localName === 'TotalItems' && $total === null) {
                    $text = trim($reader->readString());
                    $total = preg_match('/^[0-9]{1,9}$/', $text) === 1 ? (int) $text : null;
                }
            }
            if (libxml_get_errors() !== []) {
                throw new MalformedProviderResponse('Namecheap reply is not well-formed XML.');
            }
            if ($status === 'ERROR') {
                return new self(false, $errors === [] ? ['unknown'] : $errors, [], null);
            }
            if ($status !== 'OK') {
                throw new MalformedProviderResponse('Namecheap reply has no OK status.');
            }

            return new self(true, [], $items, $total);
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
