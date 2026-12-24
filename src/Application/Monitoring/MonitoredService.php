<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Monitoring;

/**
 * The services on the Service status page (THREAT-MODEL-SERVICE-STATUS.md
 * SS-1): the outside HTTPS services, and our own DNS servers (SS-14). Values are stable: Redis keys and
 * the admin API use them. Nothing outside this list is recorded or shown.
 */
enum MonitoredService: string
{
    case DomainNameApi = 'domainnameapi';
    case Go54 = 'go54';
    case Namecheap = 'namecheap';
    case Dynadot = 'dynadot';
    case Spaceship = 'spaceship';
    case Paystack = 'paystack';
    case Flutterwave = 'flutterwave';
    case Brevo = 'brevo';
    case Resend = 'resend';
    case Postmark = 'postmark';
    case ExchangeRates = 'exchange_rates';
    case Turnstile = 'turnstile';
    case PwnedPasswords = 'pwned_passwords';
    case RdapDirectory = 'rdap_directory';
    case NameServer1 = 'ns1';
    case NameServer2 = 'ns2';
    case NameServer3 = 'ns3';
    case DnsBackup = 'dns_backup';

    public function label(): string
    {
        return match ($this) {
            self::DomainNameApi => 'DomainNameAPI',
            self::Go54 => 'go54',
            self::Namecheap => 'Namecheap',
            self::Dynadot => 'Dynadot',
            self::Spaceship => 'Spaceship',
            self::Paystack => 'Paystack',
            self::Flutterwave => 'Flutterwave',
            self::Brevo => 'Brevo',
            self::Resend => 'Resend',
            self::Postmark => 'Postmark',
            self::ExchangeRates => 'Exchange rates (ExchangeRate-API)',
            self::Turnstile => 'Cloudflare Turnstile (sign-up check)',
            self::PwnedPasswords => 'Have I Been Pwned (breached passwords)',
            self::RdapDirectory => 'IANA RDAP directory',
            self::NameServer1 => 'DNS server ns1.paxoficloud.com',
            self::NameServer2 => 'DNS server ns2.paxoficloud.com',
            self::NameServer3 => 'DNS server ns3.paxoficloud.com',
            self::DnsBackup => 'Nightly DNS backup',
        };
    }

    /** @return 'registrars'|'payments'|'email'|'dns'|'other' */
    public function group(): string
    {
        return match ($this) {
            self::DomainNameApi, self::Go54, self::Namecheap, self::Dynadot, self::Spaceship => 'registrars',
            self::Paystack, self::Flutterwave => 'payments',
            self::Brevo, self::Resend, self::Postmark => 'email',
            self::NameServer1, self::NameServer2, self::NameServer3, self::DnsBackup => 'dns',
            default => 'other',
        };
    }

    /** @return list<self> the services Check now can reach: every HTTPS one, not our DNS servers (SS-18) */
    public static function overHttps(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $s): bool => $s->group() !== 'dns'));
    }
}
