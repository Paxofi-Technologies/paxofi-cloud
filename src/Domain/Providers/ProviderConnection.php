<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Providers;

use PaxofiCloud\Domain\Payments\Gateway;

/**
 * The providers whose API credentials staff may enter in the admin console,
 * and exactly which fields each takes (threat model PC-4). The credential ID,
 * environment and access level are derived here, never from a request.
 */
enum ProviderConnection: string
{
    case DomainNameApi = 'domainnameapi';
    case Namecheap = 'namecheap';
    case Dynadot = 'dynadot';
    case Spaceship = 'spaceship';
    case Go54 = 'go54';
    case Hetzner = 'hetzner';
    case Vultr = 'vultr';
    case PowerDns = 'powerdns';
    /** One connection per hosting server (THREAT-MODEL-HOSTING.md HO-5): named `whm-<server ID>`, never plain `whm`. */
    case Whm = 'whm';
    /** HO-88: the second token of the same server, only for deleting accounts: `whmdel-<server ID>`. */
    case WhmDelete = 'whmdel';
    case Paystack = 'paystack';
    case Flutterwave = 'flutterwave';

    public const int SECRET_MAX_BYTES = 2048;
    /** ADR-003 rule 6: the PowerDNS API key we set on the hidden primary (printable characters, no spaces). */
    public const string POWERDNS_KEY_FORMAT = '/^[\x21-\x7E]{32,256}$/D';
    /** Paystack's webhook signing secret (RK-1). */
    public const string PAYSTACK_SIGNING_FORMAT = '/^whsec_[A-Za-z0-9+\/=_-]{16,200}$/D';
    /** GO-2: the go54 reseller account email (sent as the `username` header, so no control characters or spaces). */
    public const string GO54_USERNAME_FORMAT = '/^[A-Za-z0-9._%+-]{1,64}@[A-Za-z0-9-]{1,63}(\.[A-Za-z0-9-]{1,63})+$/D';
    public const string GO54_KEY_FORMAT = '/^[\x21-\x7E]{8,256}$/D';
    /** HO-5: a WHM reseller; root is refused. */
    public const string WHM_USER_FORMAT = '/^(?!root$)[a-z][a-z0-9]{0,15}$/D';
    /** A token must run out within this many days. */
    public const int WHM_TOKEN_MAX_DAYS = 366;
    /** How the admin console groups connections under "API providers", in display order. */
    public const array CATEGORIES = ['domains' => 'Domain registrars', 'servers' => 'Server providers', 'payments' => 'Payment gateways'];

    public function label(): string
    {
        return match ($this) {
            self::DomainNameApi => 'DomainNameAPI (domain registrar)',
            self::Namecheap => 'Namecheap (domain registrar)',
            self::Dynadot => 'Dynadot (domain registrar)',
            self::Spaceship => 'Spaceship (domain registrar)',
            self::Go54 => 'go54, formerly Whogohost (domain registrar)',
            self::Hetzner => 'Hetzner Cloud (servers)',
            self::Vultr => 'Vultr (servers)',
            self::PowerDns => 'PowerDNS (our DNS servers)',
            self::Whm => 'cPanel hosting server',
            self::WhmDelete => 'cPanel hosting server, deleting accounts',
            self::Paystack => 'Paystack (payments)',
            self::Flutterwave => 'Flutterwave (payments)',
        };
    }

    /** @return key-of<self::CATEGORIES> */
    public function category(): string
    {
        return match ($this) {
            self::DomainNameApi, self::Namecheap, self::Dynadot, self::Spaceship, self::Go54 => 'domains',
            // Our own DNS servers are servers we run, so they sit with the server providers (ADR-003).
            self::Hetzner, self::Vultr, self::PowerDns, self::Whm, self::WhmDelete => 'servers',
            self::Paystack, self::Flutterwave => 'payments',
        };
    }

    /** @return list<ConnectionField> */
    public function fields(): array
    {
        return match ($this) {
            self::DomainNameApi => [
                new ConnectionField('reseller_id', 'Reseller ID', false, 64, null, 'DomainNameAPI reseller panel: Reseller Settings → Integration Information.'),
                new ConnectionField('api_key', 'API key', true, 256, null, 'Same page as the Reseller ID. Use the Live API key.'),
            ],
            // NC-3: Namecheap takes four values; the client IP is the server address whitelisted in the Namecheap account.
            self::Namecheap => [
                new ConnectionField('api_user', 'API user', false, 64, '/^[A-Za-z0-9_.-]{1,64}$/', 'Your Namecheap account username (the name you sign in with, shown top right in Namecheap). Not your email address.'),
                new ConnectionField('username', 'User name', false, 64, '/^[A-Za-z0-9_.-]{1,64}$/', 'For your own account, the same username as API user.'),
                new ConnectionField('api_key', 'API key', true, 128, null, 'Namecheap: Profile → Tools → Namecheap API Access → Manage. API access must be switched on.'),
                new ConnectionField('client_ip', 'Server IPv4 address (whitelisted in Namecheap)', false, 15, '/^(25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])(\.(25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])){3}$/', 'The server\'s public IPv4 address (Hetzner Cloud Console: the project → Servers). Add the same address under Whitelisted IPs on the Namecheap API Access page.'),
            ],
            // DY-2: the key authenticates, the secret only signs requests (DY-3).
            self::Dynadot => [
                new ConnectionField('api_key', 'API key', true, 256, '/^[\x21-\x7E]{8,256}$/', 'Dynadot: Tools → API. Use the production API key (not the sandbox key).'),
                new ConnectionField('api_secret', 'API secret', true, 256, '/^[\x21-\x7E]{8,256}$/', 'Same page: the API secret shown with the key. PaxofiCloud uses it only to sign requests.'),
            ],
            // SP-2, provisioning PV-99: a key with exactly domains:read, contacts:write and domains:billing.
            self::Spaceship => [
                new ConnectionField('api_key', 'API key', true, 256, '/^[\x21-\x7E]{8,256}$/', 'Spaceship: API Manager → New API key. Give it exactly the domains:read, contacts:write and domains:billing scopes, nothing else.'),
                new ConnectionField('api_secret', 'API secret', true, 256, '/^[\x21-\x7E]{8,256}$/', 'Shown once, when the key is created. Spaceship: copy it then.'),
            ],
            // GO-2: the email goes in the username header; the key only feeds the hourly token and is never sent.
            self::Go54 => [
                new ConnectionField('username', 'Reseller account email', false, 254, self::GO54_USERNAME_FORMAT, 'The email address you sign in to your go54 reseller account with.'),
                new ConnectionField('api_key', 'API key', true, 256, self::GO54_KEY_FORMAT, 'Issued by the go54 team (it is not self-service). PaxofiCloud never sends it: it only signs an hourly token.'),
            ],
            self::Hetzner => [new ConnectionField('api_token', 'API token (read & write)', true, 256, null, 'Hetzner Cloud Console: your project → Security → API tokens → Generate (Read & Write).')],
            self::Vultr => [new ConnectionField('api_key', 'API key', true, 256, null, 'Vultr: Account → API. Use a sub-user key with only the access PaxofiCloud needs.')],
            // ADR-003 rule 6, domain management DM-17: the key set as api-key on the hidden primary; only the provider worker opens it.
            self::PowerDns => [new ConnectionField('api_key', 'API key', true, 256, self::POWERDNS_KEY_FORMAT, 'The api-key value in the PowerDNS configuration on the hidden primary DNS server (at least 32 characters). Generate it there; it never goes in the repository or deploy files.')],
            // THREAT-MODEL-HOSTING.md HO-5: a reseller's token, never root's, and with the date it runs out.
            // HO-88: the same fields; the second token has other rights.
            self::Whm, self::WhmDelete => [
                new ConnectionField('username', 'Reseller user name', false, 16, self::WHM_USER_FORMAT, 'The reseller user on this server that owns the token. It is never root.'),
                new ConnectionField('token', 'API token', true, 128, '/^[A-Za-z0-9]{16,128}$/D', 'Shown once when the token is created. WHM, signed in as the reseller user: Development → Manage API Tokens → Generate Token.'),
                new ConnectionField('expires_on', 'Token expiry date', false, 10, '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', 'The expiry date you chose for the token in WHM, written like 2027-06-30 and at most a year ahead. We email staff before it runs out.'),
            ],
            // THREAT-MODEL-PAYMENTS.md PY-2, PY-4: secret keys only (never public keys); the key's test/live mode is checked at intake.
            self::Paystack => [
                // RK-1 to RK-3: a restricted key, never the full secret key, and the secret that signs webhooks.
                new ConnectionField('secret_key', 'Restricted key', true, 208, '/^rk_(test|live)_[A-Za-z0-9_-]{16,200}$/D', 'Paystack dashboard: API configuration → Restricted API keys → Create restricted key. Give it Write on Transactions and Write on Disputes & Refunds, nothing else. Staging takes a TEST key (rk_test_…); production takes a live one. The full secret key (sk_…) is refused.'),
                new ConnectionField('webhook_signing_secret', 'Webhook signing secret', true, 206, self::PAYSTACK_SIGNING_FORMAT, 'Paystack dashboard: API configuration → Webhook signing secret (whsec_…). Test and live have separate secrets; use the one for the same mode as the key.'),
            ],
            self::Flutterwave => [
                new ConnectionField('secret_key', 'Secret key', true, 160, '/^FLWSECK(_TEST)?-[A-Za-z0-9]{16,128}-X$/D', 'Flutterwave dashboard: Settings → API Keys. Staging takes the TEST secret key (FLWSECK_TEST-…); production takes the live one.'),
                new ConnectionField('webhook_secret_hash', 'Webhook secret hash', true, 128, '/^[\x21-\x7E]{32,128}$/D', 'A long random value (32+ characters) you choose. Enter the same value under Settings → Webhooks → Secret hash in Flutterwave.'),
            ],
        };
    }

    /** All of them register or create on our behalf, so their keys must be able to write. */
    public function accessLevel(): string
    {
        return 'read-write';
    }

    /**
     * Payment gateway keys are sealed to the payments intake key and stored
     * under the payments key ring, which only the payments worker holds
     * (THREAT-MODEL-PAYMENTS.md PY-3). No other worker can open them.
     */
    public function isPaymentGateway(): bool
    {
        return $this->gateway() !== null;
    }

    public function gateway(): ?Gateway
    {
        return match ($this) {
            self::Paystack => Gateway::Paystack,
            self::Flutterwave => Gateway::Flutterwave,
            default => null,
        };
    }

    /** HO-5, HO-88: one for each hosting server. */
    public function perServer(): bool
    {
        return $this === self::Whm || $this === self::WhmDelete;
    }

    /**
     * @param 'dev'|'staging'|'prod' $environment
     * @param ?string $serverId the hosting server, for WHM only (HO-5: one token per server)
     */
    public function credentialId(string $environment, ?string $serverId = null): string
    {
        return $this->connectionName($serverId) . '-' . $environment;
    }

    /** What the admin console calls this connection: the provider, or for WHM the provider and the server. */
    public function connectionName(?string $serverId = null): string
    {
        if ($this->perServer() !== ($serverId !== null) || ($serverId !== null && preg_match('/^[a-z0-9]{32}$/D', $serverId) !== 1)) {
            throw new \InvalidArgumentException('Only a WHM connection names a hosting server, and it must.');
        }

        return $serverId === null ? $this->value : $this->value . '-' . $serverId;
    }

    /**
     * The provider and hosting server a connection name stands for.
     *
     * @return array{0: self, 1: ?string}|null
     */
    public static function named(string $name): ?array
    {
        if (preg_match('/^(whm|whmdel)-([a-z0-9]{32})$/D', $name, $m) === 1) {
            return [self::from($m[1]), $m[2]];
        }
        $provider = self::tryFrom($name);

        return $provider === null || $provider->perServer() ? null : [$provider, null];
    }

    /**
     * The day the credential runs out, for those that say so (WHM, HO-5).
     *
     * @throws InvalidConnectionFields when the stored value has no real date within the allowed time
     */
    public function expiryOf(#[\SensitiveParameter] string $secret, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        if (!$this->perServer()) {
            return null;
        }
        $fields = json_decode($secret, true);
        $text = is_array($fields) && is_string($fields['expires_on'] ?? null) ? $fields['expires_on'] : '';
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $text, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $text || $date <= $now || $date > $now->modify('+' . self::WHM_TOKEN_MAX_DAYS . ' days')) {
            throw new InvalidConnectionFields('expires_on');
        }

        return $date;
    }

    /**
     * Checks submitted values against this provider's fields and returns the
     * secret to store: the bare value for one-field providers, otherwise a
     * JSON object of all fields. Every field is required, no field may be
     * added, and control characters are refused.
     *
     * @param array<array-key, mixed> $values
     * @throws InvalidConnectionFields naming the offending field (never its value)
     */
    public function secretFrom(#[\SensitiveParameter] array $values): string
    {
        $fields = $this->fields();
        $names = array_map(static fn (ConnectionField $f): string => $f->name, $fields);
        foreach (array_keys($values) as $key) {
            if (!in_array($key, $names, true)) {
                throw new InvalidConnectionFields('unknown_field');
            }
        }
        $clean = [];
        foreach ($fields as $field) {
            $value = $values[$field->name] ?? null;
            if (!is_string($value) || $value === '' || strlen($value) > $field->maxLength
                || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1
                || (!$field->secret && trim($value) !== $value)
                || ($field->pattern !== null && preg_match($field->pattern, $value) !== 1)) {
                throw new InvalidConnectionFields($field->name);
            }
            $clean[$field->name] = $value;
        }

        // Payment gateway secrets are always the JSON object the gateway adapters read (GatewayCredential).
        return count($clean) === 1 && !$this->isPaymentGateway() ? (string) reset($clean) : json_encode($clean, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @return 'dev'|'staging'|'prod' */
    public static function environmentFor(string $appEnv): string
    {
        return match ($appEnv) {
            'production' => 'prod',
            'staging' => 'staging',
            default => 'dev',
        };
    }
}
