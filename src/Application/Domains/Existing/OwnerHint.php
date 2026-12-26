<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/** The masked owner email staff see, e.g. "s•••@g•••.com" (THREAT-MODEL-EXISTING-DOMAINS.md ED-3): enough to compare, not to write to. */
final class OwnerHint
{
    public static function of(#[\SensitiveParameter] ?string $email): ?string
    {
        if ($email === null || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        $at = (int) strrpos($email, '@');
        $domain = strtolower(substr($email, $at + 1));
        $ending = (string) strrchr($domain, '.');

        return strtolower($email[0]) . '•••@' . $domain[0] . '•••' . (strlen($ending) <= 10 ? $ending : '');
    }
}
