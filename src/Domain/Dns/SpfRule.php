<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Dns;

/** Reading and extending a domain's sender rule, the TXT record that starts "v=spf1" (THREAT-MODEL-PROVISIONING.md PV-370, RFC 7208). */
final class SpfRule
{
    /** RFC 7208 section 4.6.4: terms that make the receiver ask another DNS question. */
    public const int MAX_LOOKUPS = 10;
    private const string LOOKUP = '/^[+?~-]?(?:(?:include|exists):|redirect=|(?:a|mx|ptr)(?:[:\/]|$))/i';
    private const string CLOSING = '/^(?:[+?~-]?all$|redirect=)/i';

    public static function is(DnsRecord $record): bool
    {
        return $record->type === RecordType::TXT && preg_match('/^v=spf1(?: |$)/i', $record->content) === 1;
    }

    /** The rule with this sender allowed, placed before the closing rule; unchanged when it is already there. */
    public static function allowing(string $rule, string $include): string
    {
        return self::with($rule, 'include:' . $include);
    }

    /** As allowing(), for one IPv4 address. */
    public static function allowingAddress(string $rule, string $address): string
    {
        return self::with($rule, 'ip4:' . $address);
    }

    private static function with(string $rule, string $wanted): string
    {
        $terms = self::terms($rule);
        $at = count($terms);
        foreach ($terms as $i => $term) {
            // "+" is what a term without a sign means; an address may carry the length of one address.
            if (preg_replace(['/^\+/', '/^(ip4:.+)\/32$/', '/\.$/'], ['', '$1', ''], strtolower($term)) === $wanted) {
                return $rule;
            }
            if ($at === count($terms) && preg_match(self::CLOSING, $term) === 1) {
                $at = $i;
            }
        }
        array_splice($terms, $at, 0, [$wanted]);

        return implode(' ', $terms);
    }

    /** Lookups in the rule itself; those inside another domain's rule are not counted. */
    public static function lookups(string $rule): int
    {
        return count(array_filter(self::terms($rule), static fn (string $t): bool => preg_match(self::LOOKUP, $t) === 1));
    }

    /** @return list<string> */
    private static function terms(string $rule): array
    {
        return array_values(array_filter(explode(' ', $rule), static fn (string $t): bool => $t !== ''));
    }

    private function __construct()
    {
    }
}
