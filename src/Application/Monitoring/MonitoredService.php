<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Monitoring;

/**
 * The outside HTTPS services on the Service status page
 * (THREAT-MODEL-SERVICE-STATUS.md SS-1). Values are stable: Redis keys and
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
        };
    }

    /** @return 'registrars'|'payments'|'email'|'other' */
    public function group(): string
    {
        return match ($this) {
            self::DomainNameApi, self::Go54, self::Namecheap, self::Dynadot, self::Spaceship => 'registrars',
            self::Paystack, self::Flutterwave => 'payments',
            self::Brevo, self::Resend, self::Postmark => 'email',
            default => 'other',
        };
    }
}
