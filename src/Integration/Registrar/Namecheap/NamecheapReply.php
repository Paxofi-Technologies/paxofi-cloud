<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Namecheap;

use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;

/**
 * A Namecheap reply to a registration command, read under the NC-4 rules
 * (THREAT-MODEL-PROVISIONING.md PV-83): stream reader, no network, no
 * entities, DOCTYPE refused, depth capped. Only `ApiResponse@Status`,
 * `Error@Number` and the requested attributes of the first result element
 * are kept, and the text of the first element of each requested name (at
 * most 32 characters, PV-160); error text and everything else are ignored.
 */
final readonly class NamecheapReply
{
    public const int MAX_DEPTH = 8;
    private const int MAX_ATTRIBUTE_LENGTH = 255;
    private const int MAX_TEXT_LENGTH = 32;

    /**
     * @param list<string> $errors error numbers ('unknown' for one that is not a number)
     * @param array<string, string>|null $result the requested attributes of the result element, null when it is absent
     * @param array<string, string> $texts the text of the first element of each requested name
     */
    private function __construct(public bool $ok, public array $errors, public ?array $result, public array $texts = [])
    {
    }

    /**
     * @param list<string> $attributes the result element's attributes to keep
     * @param list<string> $textElements elements whose text to keep, first occurrence only
     * @throws MalformedProviderResponse
     */
    public static function parse(string $xml, string $resultElement, array $attributes, array $textElements = []): self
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
            $result = null;
            $texts = [];
            while ($reader->read()) {
                if ($reader->nodeType === \XMLReader::DOC_TYPE || $reader->depth > self::MAX_DEPTH) {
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
                } elseif (in_array($reader->localName, $textElements, true) && !isset($texts[$reader->localName])) {
                    $text = trim($reader->readString());
                    if ($text !== '' && strlen($text) <= self::MAX_TEXT_LENGTH) {
                        $texts[$reader->localName] = $text;
                    }
                } elseif ($reader->localName === $resultElement && $result === null) {
                    $result = [];
                    foreach ($attributes as $name) {
                        $value = $reader->getAttribute($name);
                        if (is_string($value) && strlen($value) <= self::MAX_ATTRIBUTE_LENGTH) {
                            $result[$name] = $value;
                        }
                    }
                }
            }
            if (libxml_get_errors() !== []) {
                throw new MalformedProviderResponse('Namecheap reply is not well-formed XML.');
            }
            if ($status === 'ERROR') {
                return new self(false, $errors === [] ? ['unknown'] : $errors, null);
            }
            if ($status !== 'OK') {
                throw new MalformedProviderResponse('Namecheap reply has no OK status.');
            }

            return new self(true, [], $result, $texts);
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
