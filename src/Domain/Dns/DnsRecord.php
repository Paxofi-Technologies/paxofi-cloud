<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Dns;

/**
 * One DNS record of a customer's zone, checked strictly per type (domain
 * management threat model DM-14): the name is inside the zone, the TTL is
 * 300 to 86,400 seconds, host names are LDH labels, text is printable ASCII
 * with no control characters, CAA tags come from an allow-list and SRV
 * fields are bounded. The content is kept in one canonical form, so the same
 * record typed two ways is the same record.
 *
 * The name is relative to the zone: "@" is the zone itself, "www" is
 * www.<zone>. Records are sent to the DNS servers as structured data, one
 * record set at a time, never as zone file text.
 */
final readonly class DnsRecord
{
    public const string APEX = '@';
    public const int MIN_TTL = 300;
    public const int MAX_TTL = 86400;
    public const int DEFAULT_TTL = 3600;
    public const int MAX_TXT_BYTES = 2048;
    /** DM-14: a TXT record is sent as strings of at most this many bytes. */
    public const int TXT_STRING_BYTES = 255;
    public const int MAX_CAA_VALUE = 255;
    /** The fields a record can carry in a request; which ones a type uses is in TYPE_FIELDS. */
    public const array FIELDS = ['name', 'type', 'ttl', 'value', 'priority', 'weight', 'port', 'flags', 'tag'];
    private const array EXTRA_FIELDS = ['priority', 'weight', 'port', 'flags', 'tag'];
    private const array TYPE_FIELDS = [
        'A' => [],
        'AAAA' => [],
        'CNAME' => [],
        'TXT' => [],
        'MX' => ['priority'],
        'SRV' => ['priority', 'weight', 'port'],
        'CAA' => ['flags', 'tag'],
    ];
    /** One label: letters, digits, hyphens and underscores (service labels and DKIM selectors), no hyphen at either end. */
    private const string LABEL = '/^(?:[a-z0-9_]|[a-z0-9_][a-z0-9_-]{0,61}[a-z0-9_])$/D';
    private const string SRV_SERVICE = '/^_[a-z0-9](?:[a-z0-9-]{0,13}[a-z0-9])?$/D';
    private const array SRV_PROTOCOLS = ['_tcp', '_udp', '_tls', '_sctp'];
    private const array CAA_TAGS = ['issue', 'issuewild', 'iodef'];
    private const array CAA_FLAGS = [0, 128];
    private const string PRINTABLE = '/^[\x20-\x7E]+$/D';
    /** issue and issuewild: an issuer domain (or none) and optional parameters after a semicolon. */
    private const string CAA_ISSUE = '/^[A-Za-z0-9.-]*(?:\s*;[\x20\x21\x23-\x5B\x5D-\x7E]*)?$/D';
    private const string CAA_IODEF = '/^(?:mailto:|https:\/\/)[\x21\x23-\x5B\x5D-\x7E]+$/D';

    private function __construct(
        public string $name,
        public RecordType $type,
        public int $ttl,
        public string $content,
    ) {
    }

    /**
     * A record from a customer request.
     *
     * @param array<array-key, mixed> $input name, type, ttl, value and, by type, priority, weight, port, flags, tag
     * @param string $zone the domain, lower case, already checked
     * @throws DnsRecordInvalid
     */
    public static function parse(array $input, string $zone): self
    {
        $rawType = $input['type'] ?? null;
        $type = is_string($rawType) ? RecordType::tryFrom(strtoupper($rawType)) : null;
        if ($type === null) {
            throw new DnsRecordInvalid(['type' => $rawType === null ? DnsRecordInvalid::REQUIRED : DnsRecordInvalid::INVALID]);
        }
        $errors = [];
        foreach (array_diff(self::EXTRA_FIELDS, self::TYPE_FIELDS[$type->value]) as $field) {
            if (($input[$field] ?? null) !== null) {
                $errors[$field] = DnsRecordInvalid::NOT_ALLOWED;
            }
        }
        $name = self::name($input['name'] ?? null, $zone, $errors);
        $ttl = $input['ttl'] ?? self::DEFAULT_TTL;
        if (!is_int($ttl)) {
            $errors['ttl'] = DnsRecordInvalid::INVALID;
        } elseif ($ttl < self::MIN_TTL || $ttl > self::MAX_TTL) {
            $errors['ttl'] = DnsRecordInvalid::OUT_OF_RANGE;
        }
        $value = $input['value'] ?? null;
        $content = match ($type) {
            RecordType::A => self::address($value, FILTER_FLAG_IPV4, $errors),
            RecordType::AAAA => self::address($value, FILTER_FLAG_IPV6, $errors),
            RecordType::CNAME => self::cname($name, $value, $zone, $errors),
            RecordType::MX => self::mx($input, $errors),
            RecordType::TXT => self::txt($value, $errors),
            RecordType::SRV => self::srv($name, $input, $errors),
            RecordType::CAA => self::caa($input, $errors),
        };
        if ($errors !== [] || $content === null || !is_int($ttl)) {
            throw new DnsRecordInvalid($errors === [] ? ['value' => DnsRecordInvalid::INVALID] : $errors);
        }

        return new self($name, $type, $ttl, $content);
    }

    /** A record read back from storage, where it was written by parse(). */
    public static function stored(string $name, string $type, int $ttl, string $content): self
    {
        return new self($name, RecordType::from($type), $ttl, $content);
    }

    public function withTtl(int $ttl): self
    {
        return new self($this->name, $this->type, $ttl, $this->content);
    }

    /** Same name and type: the same record set. */
    public function sameSet(self $other): bool
    {
        return $this->name === $other->name && $this->type === $other->type;
    }

    public function sameRecord(self $other): bool
    {
        return $this->sameSet($other) && $this->content === $other->content;
    }

    public function equals(self $other): bool
    {
        return $this->sameRecord($other) && $this->ttl === $other->ttl;
    }

    /** The record's full name, without the final dot. */
    public function fqdn(string $zone): string
    {
        return $this->name === self::APEX ? $zone : $this->name . '.' . $zone;
    }

    /**
     * The content as the DNS server's API takes it: host names end in a dot
     * and TXT is split into quoted strings of at most 255 bytes (DM-14).
     */
    public function providerContent(): string
    {
        $absolute = static fn (string $host): string => $host === '.' ? '.' : $host . '.';

        switch ($this->type) {
            case RecordType::CNAME:
                return $absolute($this->content);
            case RecordType::MX:
                [$priority, $host] = explode(' ', $this->content, 2);

                return $priority . ' ' . $absolute($host);
            case RecordType::SRV:
                [$priority, $weight, $port, $target] = explode(' ', $this->content, 4);

                return implode(' ', [$priority, $weight, $port, $absolute($target)]);
            case RecordType::TXT:
                $strings = [];
                foreach (str_split($this->content, self::TXT_STRING_BYTES) as $part) {
                    $strings[] = '"' . addcslashes($part, '"\\') . '"';
                }

                return implode(' ', $strings);
            default:
                return $this->content;
        }
    }

    /** The host name a CNAME, MX or SRV record sends traffic to (no final dot), or null for other types (dangling-DNS scan, PV-352). */
    public function targetHost(): ?string
    {
        return match ($this->type) {
            RecordType::CNAME => $this->content,
            RecordType::MX => explode(' ', $this->content, 2)[1] ?? null,
            RecordType::SRV => explode(' ', $this->content, 4)[3] ?? null,
            default => null,
        };
    }

    /**
     * The record as the API shows it, in the same fields a request uses.
     *
     * @return array<string, string|int>
     */
    public function fields(): array
    {
        $fields = ['name' => $this->name, 'type' => $this->type->value, 'ttl' => $this->ttl];
        switch ($this->type) {
            case RecordType::MX:
                [$priority, $host] = explode(' ', $this->content, 2);

                return $fields + ['value' => $host, 'priority' => (int) $priority];
            case RecordType::SRV:
                [$priority, $weight, $port, $target] = explode(' ', $this->content, 4);

                return $fields + ['value' => $target, 'priority' => (int) $priority, 'weight' => (int) $weight, 'port' => (int) $port];
            case RecordType::CAA:
                if (preg_match('/^(0|128) ([a-z]+) "(.*)"$/sD', $this->content, $m) !== 1) {
                    throw new \UnexpectedValueException('Stored CAA record is not canonical.');
                }

                return $fields + ['value' => $m[3], 'flags' => (int) $m[1], 'tag' => $m[2]];
            default:
                return $fields + ['value' => $this->content];
        }
    }

    /** @param array<string, string> $errors */
    private static function name(mixed $raw, string $zone, array &$errors): string
    {
        if ($raw === null || $raw === '') {
            return self::APEX;
        }
        if (!is_string($raw)) {
            $errors['name'] = DnsRecordInvalid::INVALID;

            return self::APEX;
        }
        $name = strtolower(trim($raw));
        if ($name === '' || $name === self::APEX) {
            return self::APEX;
        }
        $absolute = str_ends_with($name, '.');
        if ($absolute) {
            $name = substr($name, 0, -1);
        }
        // DM-14: a name typed in full must be inside this zone; anything else is relative to it.
        if ($name === $zone) {
            return self::APEX;
        }
        if (str_ends_with($name, '.' . $zone)) {
            $name = substr($name, 0, -strlen($zone) - 1);
        } elseif ($absolute) {
            $errors['name'] = DnsRecordInvalid::OUTSIDE_ZONE;

            return self::APEX;
        }
        if (strlen($name) + 1 + strlen($zone) > 253) {
            $errors['name'] = DnsRecordInvalid::TOO_LONG;

            return self::APEX;
        }
        foreach (explode('.', $name) as $i => $label) {
            // A wildcard is a whole label, and only the leftmost one.
            if (($label === '*' && $i === 0) || preg_match(self::LABEL, $label) === 1) {
                continue;
            }
            $errors['name'] = DnsRecordInvalid::INVALID;

            return self::APEX;
        }

        return $name;
    }

    /** @param array<string, string> $errors */
    private static function host(mixed $raw, string $field, array &$errors, bool $allowRoot = false): ?string
    {
        if (!is_string($raw) || trim($raw) === '') {
            $errors[$field] = $raw === null || is_string($raw) ? DnsRecordInvalid::REQUIRED : DnsRecordInvalid::INVALID;

            return null;
        }
        $host = strtolower(trim($raw));
        if ($allowRoot && $host === '.') {
            return '.';
        }
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }
        if (strlen($host) > 253) {
            $errors[$field] = DnsRecordInvalid::TOO_LONG;

            return null;
        }
        $labels = explode('.', $host);
        $valid = count($labels) >= 2 && preg_match('/^[0-9]+$/D', (string) end($labels)) !== 1;
        foreach ($labels as $label) {
            $valid = $valid && preg_match(self::LABEL, $label) === 1;
        }
        if (!$valid) {
            $errors[$field] = DnsRecordInvalid::INVALID;

            return null;
        }

        return $host;
    }

    /**
     * @param array<array-key, mixed> $input
     * @param array<string, string> $errors
     */
    private static function int(array $input, string $field, int $min, int $max, array &$errors, ?int $default = null): ?int
    {
        $value = $input[$field] ?? $default;
        if ($value === null) {
            $errors[$field] = DnsRecordInvalid::REQUIRED;

            return null;
        }
        if (!is_int($value)) {
            $errors[$field] = DnsRecordInvalid::INVALID;

            return null;
        }
        if ($value < $min || $value > $max) {
            $errors[$field] = DnsRecordInvalid::OUT_OF_RANGE;

            return null;
        }

        return $value;
    }

    /** @param array<string, string> $errors */
    private static function address(mixed $value, int $family, array &$errors): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            $errors['value'] = DnsRecordInvalid::REQUIRED;

            return null;
        }
        $value = trim($value);
        $packed = filter_var($value, FILTER_VALIDATE_IP, $family) === false ? false : @inet_pton($value);
        $canonical = $packed === false ? false : inet_ntop($packed);
        if ($canonical === false) {
            $errors['value'] = DnsRecordInvalid::INVALID;

            return null;
        }

        return strtolower($canonical);
    }

    /** @param array<string, string> $errors */
    private static function cname(string $name, mixed $value, string $zone, array &$errors): ?string
    {
        // DM-14: never at the apex, where the zone's SOA and NS records live.
        if ($name === self::APEX) {
            $errors['name'] = DnsRecordInvalid::APEX;
        }
        $target = self::host($value, 'value', $errors);
        if ($target !== null && $target === ($name === self::APEX ? $zone : $name . '.' . $zone)) {
            $errors['value'] = DnsRecordInvalid::INVALID;

            return null;
        }

        return $target;
    }

    /**
     * @param array<array-key, mixed> $input
     * @param array<string, string> $errors
     */
    private static function mx(array $input, array &$errors): ?string
    {
        $priority = self::int($input, 'priority', 0, 65535, $errors);
        // RFC 7505: "." with priority 0 says the domain takes no mail.
        $host = self::host($input['value'] ?? null, 'value', $errors, true);
        if ($host === '.' && $priority !== null && $priority !== 0) {
            $errors['value'] = DnsRecordInvalid::INVALID;

            return null;
        }

        return $priority === null || $host === null ? null : $priority . ' ' . $host;
    }

    /** @param array<string, string> $errors */
    private static function txt(mixed $value, array &$errors): ?string
    {
        if (!is_string($value) || $value === '') {
            $errors['value'] = DnsRecordInvalid::REQUIRED;

            return null;
        }
        if (strlen($value) > self::MAX_TXT_BYTES) {
            $errors['value'] = DnsRecordInvalid::TOO_LONG;

            return null;
        }
        if (preg_match(self::PRINTABLE, $value) !== 1) {
            $errors['value'] = DnsRecordInvalid::INVALID;

            return null;
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $input
     * @param array<string, string> $errors
     */
    private static function srv(string $name, array $input, array &$errors): ?string
    {
        // The name starts _service._protocol, for example _sip._tcp or _sip._tcp.office.
        $labels = $name === self::APEX ? [] : explode('.', $name);
        if (count($labels) < 2 || preg_match(self::SRV_SERVICE, $labels[0]) !== 1 || !in_array($labels[1], self::SRV_PROTOCOLS, true)) {
            $errors['name'] ??= DnsRecordInvalid::INVALID;
        }
        $priority = self::int($input, 'priority', 0, 65535, $errors);
        $weight = self::int($input, 'weight', 0, 65535, $errors);
        $port = self::int($input, 'port', 0, 65535, $errors);
        // "." says the service is not offered here.
        $target = self::host($input['value'] ?? null, 'value', $errors, true);
        if ($priority === null || $weight === null || $port === null || $target === null) {
            return null;
        }

        return implode(' ', [$priority, $weight, $port, $target]);
    }

    /**
     * @param array<array-key, mixed> $input
     * @param array<string, string> $errors
     */
    private static function caa(array $input, array &$errors): ?string
    {
        $flags = $input['flags'] ?? 0;
        if (!is_int($flags) || !in_array($flags, self::CAA_FLAGS, true)) {
            $errors['flags'] = DnsRecordInvalid::INVALID;
        }
        $tag = $input['tag'] ?? null;
        if (!is_string($tag) || !in_array($tag, self::CAA_TAGS, true)) {
            $errors['tag'] = $tag === null ? DnsRecordInvalid::REQUIRED : DnsRecordInvalid::INVALID;
            $tag = null;
        }
        $value = $input['value'] ?? null;
        if (!is_string($value) || trim($value) === '') {
            $errors['value'] = DnsRecordInvalid::REQUIRED;

            return null;
        }
        $value = trim($value);
        if (strlen($value) > self::MAX_CAA_VALUE) {
            $errors['value'] = DnsRecordInvalid::TOO_LONG;

            return null;
        }
        if ($tag !== null) {
            if (preg_match($tag === 'iodef' ? self::CAA_IODEF : self::CAA_ISSUE, $value) !== 1) {
                $errors['value'] = DnsRecordInvalid::INVALID;

                return null;
            }
        }
        if (!is_int($flags) || $tag === null || isset($errors['flags'])) {
            return null;
        }

        return $flags . ' ' . $tag . ' "' . $value . '"';
    }
}
