<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Dns;

/**
 * The records one email service needs on a domain (THREAT-MODEL-PROVISIONING.md
 * PV-367). What is the same for every customer is fixed here; what only the
 * service can give (Microsoft's mail server, verification codes, signing
 * keys) comes from the customer and must look like that service's own value.
 */
final readonly class EmailSetup
{
    /** The request fields besides the provider; each provider takes some of them. */
    public const array FIELDS = ['mail_host', 'region', 'spf', 'verification', 'dkim_selector', 'dkim_value', 'dkim_target_1', 'dkim_target_2'];
    private const array PROVIDER_FIELDS = [
        'google' => ['verification', 'dkim_selector', 'dkim_value'],
        'microsoft' => ['mail_host', 'verification', 'dkim_target_1', 'dkim_target_2'],
        'zoho' => ['region', 'spf', 'verification', 'dkim_selector', 'dkim_value'],
    ];
    private const array VERIFICATION = [
        'google' => '/^google-site-verification=[A-Za-z0-9_-]{20,100}$/D',
        'microsoft' => '/^MS=ms[0-9]{4,20}$/Di',
        'zoho' => '/^zoho-verification=[A-Za-z0-9._-]{4,120}$/D',
    ];
    /** Google's older mail servers, which it still supports: a domain that uses them is left as it is (PV-369). */
    private const array GOOGLE_OLDER = [
        'aspmx.l.google.com', 'alt1.aspmx.l.google.com', 'alt2.aspmx.l.google.com', 'alt3.aspmx.l.google.com', 'alt4.aspmx.l.google.com',
        'aspmx2.googlemail.com', 'aspmx3.googlemail.com', 'aspmx4.googlemail.com', 'aspmx5.googlemail.com',
    ];
    private const string MICROSOFT_HOST = '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.){1,4}(?:mail\.protection\.outlook\.com|mx\.microsoft)$/D';
    private const string MICROSOFT_DKIM = '/^selector%d-[a-z0-9-]{1,63}\._domainkey\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.){1,4}(?:onmicrosoft\.com|dkim\.mail\.microsoft)$/D';
    /** The sender rule names Zoho gives, by where the account is hosted. */
    private const array ZOHO_SENDERS = [
        'com' => ['zohomail.com', 'zoho.com', 'one.zoho.com'],
        'eu' => ['zohomail.eu', 'zoho.eu', 'one.zoho.eu'],
    ];
    private const string SELECTOR = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D';
    private const string DKIM_KEY = '/^v=DKIM1;\s*(?:[a-oq-z]=[A-Za-z0-9:*-]+;\s*)*p=[A-Za-z0-9+\/]{40,1500}={0,2};?$/D';

    /**
     * @param list<DnsRecord> $mail the domain's own MX records
     * @param string $sender the name the sender rule must include
     * @param string $closing how a new sender rule ends, as the provider publishes it
     * @param list<DnsRecord> $owned records that must be alone at their name (autodiscover, signing keys)
     * @param ?DnsRecord $verification
     */
    private function __construct(
        public EmailProvider $provider,
        public array $mail,
        public string $sender,
        public string $closing,
        public array $owned,
        public ?DnsRecord $verification,
    ) {
    }

    /**
     * @param array<array-key, mixed> $input provider and the fields it takes
     * @throws DnsRecordInvalid
     */
    public static function parse(array $input, string $zone): self
    {
        $raw = $input['provider'] ?? null;
        $provider = is_string($raw) ? EmailProvider::tryFrom($raw) : null;
        if ($provider === null) {
            throw new DnsRecordInvalid(['provider' => $raw === null ? DnsRecordInvalid::REQUIRED : DnsRecordInvalid::INVALID]);
        }
        $errors = [];
        $values = [];
        foreach (self::FIELDS as $field) {
            $value = $input[$field] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if (!in_array($field, self::PROVIDER_FIELDS[$provider->value], true)) {
                $errors[$field] = DnsRecordInvalid::NOT_ALLOWED;
            } elseif (!is_string($value)) {
                $errors[$field] = DnsRecordInvalid::INVALID;
            } elseif (strlen($value) > DnsRecord::MAX_TXT_BYTES) {
                $errors[$field] = DnsRecordInvalid::TOO_LONG;
            } elseif (trim($value) !== '') {
                $values[$field] = trim($value);
            }
        }
        $code = $values['verification'] ?? null;
        if ($code !== null) {
            $code = trim($code, '"');
            if (preg_match(self::VERIFICATION[$provider->value], $code) !== 1) {
                $errors['verification'] = DnsRecordInvalid::INVALID;
            }
        }
        [$hosts, $sender, $closing, $owned] = match ($provider) {
            EmailProvider::Google => [[1 => 'smtp.google.com'], '_spf.google.com', '~all', self::key($values, 'google', $zone, $errors)],
            EmailProvider::Microsoft => [
                [0 => self::microsoftHost($values, $errors)],
                'spf.protection.outlook.com',
                '-all',
                ['autodiscover' => ['CNAME', 'autodiscover.outlook.com']] + self::microsoftKeys($values, $errors),
            ],
            EmailProvider::Zoho => self::zoho($values, $zone, $errors),
        };
        if ($errors !== []) {
            throw new DnsRecordInvalid($errors);
        }
        $mail = [];
        foreach ($hosts as $priority => $host) {
            $mail[] = DnsRecord::parse(['type' => 'MX', 'priority' => $priority, 'value' => $host], $zone);
        }
        $alone = [];
        foreach ($owned as $name => [$type, $value]) {
            $alone[] = DnsRecord::parse(['name' => $name, 'type' => $type, 'value' => $value], $zone);
        }

        return new self($provider, $mail, $sender, $closing, $alone, $code === null ? null : DnsRecord::parse(['type' => 'TXT', 'value' => $code], $zone));
    }

    /**
     * Whether these mail servers already deliver to this provider and should stay.
     *
     * @param list<DnsRecord> $current
     */
    public function keeps(array $current): bool
    {
        if ($this->provider !== EmailProvider::Google || $current === []) {
            return false;
        }
        $hosts = array_map(static fn (DnsRecord $r): string => (string) $r->targetHost(), $current);

        return in_array(self::GOOGLE_OLDER[0], $hosts, true) && array_diff($hosts, self::GOOGLE_OLDER) === [];
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private static function microsoftHost(array $values, array &$errors): string
    {
        $host = self::host($values['mail_host'] ?? '');
        if (preg_match(self::MICROSOFT_HOST, $host) !== 1) {
            $errors['mail_host'] ??= $host === '' ? DnsRecordInvalid::REQUIRED : DnsRecordInvalid::INVALID;
        }

        return $host;
    }

    /**
     * Microsoft signs with two names that point back to it: both or neither.
     *
     * @param array<string, string> $values
     * @param array<string, string> $errors
     * @return array<string, array{string, string}>
     */
    private static function microsoftKeys(array $values, array &$errors): array
    {
        if (!isset($values['dkim_target_1']) && !isset($values['dkim_target_2'])) {
            return [];
        }
        $keys = [];
        foreach ([1, 2] as $n) {
            $field = 'dkim_target_' . $n;
            $target = self::host($values[$field] ?? '');
            if (preg_match(sprintf(self::MICROSOFT_DKIM, $n), $target) !== 1) {
                $errors[$field] ??= $target === '' ? DnsRecordInvalid::REQUIRED : DnsRecordInvalid::INVALID;
            }
            $keys['selector' . $n . '._domainkey'] = ['CNAME', $target];
        }

        return $keys;
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     * @return array{array<int, string>, string, string, array<string, array{string, string}>}
     */
    private static function zoho(array $values, string $zone, array &$errors): array
    {
        $region = $values['region'] ?? '';
        $senders = self::ZOHO_SENDERS[$region] ?? null;
        if ($senders === null) {
            $errors['region'] ??= $region === '' ? DnsRecordInvalid::REQUIRED : DnsRecordInvalid::INVALID;
        }
        // Zoho shows the whole rule, "v=spf1 include:zohomail.com ~all"; the name alone is taken too.
        $typed = strtolower(trim($values['spf'] ?? '', '"'));
        $sender = preg_match('/^v=spf1 +include:([a-z0-9.-]+) +[~-]all$/D', $typed, $m) === 1 ? $m[1] : $typed;
        if ($typed === '') {
            $errors['spf'] ??= DnsRecordInvalid::REQUIRED;
        } elseif ($senders !== null && !in_array($sender, $senders, true)) {
            $errors['spf'] = DnsRecordInvalid::INVALID;
        }

        return [
            [10 => 'mx.zoho.' . $region, 20 => 'mx2.zoho.' . $region, 50 => 'mx3.zoho.' . $region],
            $sender,
            '~all',
            self::key($values, null, $zone, $errors),
        ];
    }

    /**
     * A signing key published as text at <selector>._domainkey.
     *
     * @param array<string, string> $values
     * @param array<string, string> $errors
     * @return array<string, array{string, string}>
     */
    private static function key(array $values, ?string $defaultSelector, string $zone, array &$errors): array
    {
        $value = $values['dkim_value'] ?? null;
        $selector = $values['dkim_selector'] ?? null;
        if ($value === null) {
            if ($selector !== null) {
                $errors['dkim_value'] ??= DnsRecordInvalid::REQUIRED;
            }

            return [];
        }
        // Providers show long keys as several quoted strings; DNS joins them.
        $value = str_replace('"', '', (string) preg_replace('/"\s+"/', '', $value));
        if (preg_match(self::DKIM_KEY, $value) !== 1) {
            $errors['dkim_value'] = DnsRecordInvalid::INVALID;
        }
        $selector = self::host($selector ?? $defaultSelector ?? '');
        $selector = (string) preg_replace('/\._domainkey(?:\.' . preg_quote($zone, '/') . ')?$/D', '', $selector);
        if (preg_match(self::SELECTOR, $selector) !== 1) {
            $errors['dkim_selector'] ??= $selector === '' ? DnsRecordInvalid::REQUIRED : DnsRecordInvalid::INVALID;
        }

        return [$selector . '._domainkey' => ['TXT', $value]];
    }

    private static function host(string $value): string
    {
        $host = strtolower($value);

        return str_ends_with($host, '.') ? substr($host, 0, -1) : $host;
    }
}
