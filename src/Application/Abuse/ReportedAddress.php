<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Abuse;

/** The name in an address somebody reported, read as text only: nothing is opened, resolved or looked up (THREAT-MODEL-ABUSE-REPORTS.md AB-8, AB-9). */
final class ReportedAddress
{
    private const string NAME = '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D';

    private function __construct()
    {
    }

    /** Of a web address, a bare domain or an email address, also as written to keep it from being clicked ("hxxp://shop[.]example"). Null when it cannot be read. */
    public static function host(string $address): ?string
    {
        $text = str_ireplace(['[.]', '(.)', '[dot]', '[:]', '[at]'], ['.', '.', '.', ':', '@'], trim($address));
        $text = preg_replace('~^[a-z][a-z0-9+.-]*:(?://)?(?=[^0-9/])~i', '', $text) ?? '';
        $text = substr($text, 0, strcspn($text, "/?#\\ \t"));
        $at = strrpos($text, '@');
        $text = $at === false ? $text : substr($text, $at + 1);
        $host = strtolower(rtrim(preg_replace('/:[0-9]{1,5}$/D', '', $text) ?? '', '.'));

        return strlen($host) <= 253 && preg_match(self::NAME, $host) === 1 ? $host : null;
    }

    /**
     * The name and every name above it, longest first: what it may be a part of.
     *
     * @return list<string>
     */
    public static function namesAbove(string $host): array
    {
        $labels = explode('.', $host);
        $names = [];
        for ($i = 0; $i < count($labels) - 1; ++$i) {
            $names[] = implode('.', array_slice($labels, $i));
        }

        return array_slice($names, -10);
    }
}
