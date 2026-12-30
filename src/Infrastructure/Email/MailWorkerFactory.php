<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Email;

use PaxofiCloud\Integration\Provider\Http\MonitoredTransport;
use PaxofiCloud\Application\Contracts\ServiceCallLog;
use PaxofiCloud\Application\Monitoring\MonitoredService;
use Paxofi\Core\Contracts\Configuration;
use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Logger;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\TransactionalEmailSender;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailDeliveryFailed;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Email\FailoverEmailSender;
use PaxofiCloud\Infrastructure\Time\SystemClock;
use PaxofiCloud\Integration\Email\BrevoAccountQuota;
use PaxofiCloud\Integration\Email\BrevoEmailSender;
use PaxofiCloud\Integration\Email\PostmarkEmailSender;
use PaxofiCloud\Integration\Email\ResendEmailSender;
use PaxofiCloud\Integration\Email\Sender;
use PaxofiCloud\Integration\Email\Smtp\SmtpEmailSender;
use PaxofiCloud\Integration\Email\Smtp\SmtpServer;
use PaxofiCloud\Integration\Email\Smtp\StreamSmtpConnector;
use PaxofiCloud\Integration\Provider\Http\ProviderHttpClient;
use PaxofiCloud\Integration\Provider\ProviderCredential;

/**
 * Builds the mail worker from configuration plus secrets read from the
 * worker's process environment only (threat model E-6):
 *   EMAIL_OUTBOX_PUBLIC_KEY, EMAIL_OUTBOX_SECRET_KEY, POSTMARK_SERVER_TOKEN,
 *   RESEND_API_KEY, BREVO_API_KEY, BREVO_SMTP_LOGIN/BREVO_SMTP_KEY (Brevo's
 *   relay), SMTP_HOST/SMTP_PORT/SMTP_USERNAME/SMTP_PASSWORD[_B64]/SMTP_TLS_NAME
 *   (our own mail server). Each provider is optional; at least one is required.
 *
 * EMAIL_PROVIDER picks the primary and EMAIL_FAILOVER_PROVIDER the secondary
 * (threat model E-14). Every provider keeps its own credentials, so switching
 * between Brevo's API, Brevo's SMTP relay, our own mail server, Postmark and
 * Resend is one variable and never touches a secret or the code.
 */
final class MailWorkerFactory
{
    /** @param \Closure(string): (string|false) $getenv */
    /** @param (\Closure(EmailDeliveryFailed): void)|null $onFailure told of every provider failure (delivery alerts, E-17) */
    public static function create(Configuration $config, Connection $connection, Repository $repository, Logger $logger, ?\Closure $getenv = null, ?\Closure $onFailure = null, ?ServiceCallLog $calls = null): EmailWorker
    {
        $getenv ??= static fn (string $name): string|false => getenv($name);
        $clock = new SystemClock();
        $sealer = OutboxSealer::forOpening(self::required($getenv, 'EMAIL_OUTBOX_PUBLIC_KEY'), self::required($getenv, 'EMAIL_OUTBOX_SECRET_KEY'));

        return new EmailWorker(
            new MysqlEmailOutbox($connection, $repository, $sealer, $clock),
            $sealer,
            new EmailTemplates(self::string($config, 'app.url'), 'PaxofiCloud', self::optionalString($config, 'app.admin_url'), self::optionalString($config, 'app.email_logo_site')),
            self::sender($config, $getenv, $onFailure, $calls),
            RecipientPolicy::fromEnvironment(self::string($config, 'app.env'), self::string($config, 'mail.recipient_allowlist')),
            $clock,
            $logger,
            self::int($config, 'mail.hourly_cap'),
        );
    }

    public const array PROVIDERS = ['postmark', 'resend', 'brevo', 'brevo-smtp', 'smtp'];

    /** Brevo's SMTP relay (E-14): fixed host, STARTTLS submission port. */
    public const string BREVO_SMTP_HOST = 'smtp-relay.brevo.com';

    /**
     * @param \Closure(string): (string|false) $getenv
     * @param (\Closure(EmailDeliveryFailed): void)|null $onFailure
     */
    /**
     * Brevo's remaining-credits reader for the quota warning (E-18), or null
     * when BREVO_API_KEY is not set. Same key, transport and monitoring as
     * sending; read only.
     *
     * @param \Closure(string): (string|false) $getenv
     */
    public static function brevoQuota(\Closure $getenv, Logger $logger, ?ServiceCallLog $calls = null): ?BrevoAccountQuota
    {
        $key = $getenv('BREVO_API_KEY');
        if (!is_string($key) || $key === '') {
            return null;
        }
        $transport = new ProviderHttpClient([BrevoEmailSender::endpoint()]);
        if ($calls !== null) {
            $transport = new MonitoredTransport($transport, $calls, new SystemClock(), [[BrevoEmailSender::endpoint(), MonitoredService::Brevo]]);
        }

        return new BrevoAccountQuota($transport, new ProviderCredential('brevo-api', $key), $logger);
    }

    public static function sender(Configuration $config, \Closure $getenv, ?\Closure $onFailure = null, ?ServiceCallLog $calls = null): TransactionalEmailSender
    {
        $from = new Sender(self::string($config, 'mail.from_name'), new EmailAddress(self::string($config, 'mail.from_address')));
        $transport = new ProviderHttpClient([PostmarkEmailSender::endpoint(), ResendEmailSender::endpoint(), BrevoEmailSender::endpoint()]);
        if ($calls !== null) {
            // Service status SS-2: outcomes of real calls, never their content.
            $transport = new MonitoredTransport($transport, $calls, new SystemClock(), [
                [PostmarkEmailSender::endpoint(), MonitoredService::Postmark],
                [ResendEmailSender::endpoint(), MonitoredService::Resend],
                [BrevoEmailSender::endpoint(), MonitoredService::Brevo],
            ]);
        }

        $senders = [];
        $postmark = $getenv('POSTMARK_SERVER_TOKEN');
        if (is_string($postmark) && $postmark !== '') {
            $senders['postmark'] = new PostmarkEmailSender($transport, new ProviderCredential('postmark-server', $postmark), $from);
        }
        $resend = $getenv('RESEND_API_KEY');
        if (is_string($resend) && $resend !== '') {
            $senders['resend'] = new ResendEmailSender($transport, new ProviderCredential('resend-sending', $resend), $from);
        }
        $brevo = $getenv('BREVO_API_KEY');
        if (is_string($brevo) && $brevo !== '') {
            $senders['brevo'] = new BrevoEmailSender($transport, new ProviderCredential('brevo-api', $brevo), $from);
        }

        $brevoLogin = $getenv('BREVO_SMTP_LOGIN');
        $brevoSmtpKey = $getenv('BREVO_SMTP_KEY');
        if (is_string($brevoLogin) && $brevoLogin !== '' && is_string($brevoSmtpKey) && $brevoSmtpKey !== '') {
            $senders['brevo-smtp'] = new SmtpEmailSender(
                new StreamSmtpConnector(),
                new SmtpServer(self::BREVO_SMTP_HOST, SmtpServer::STARTTLS_PORT),
                $brevoLogin,
                new ProviderCredential('brevo-smtp', $brevoSmtpKey),
                $from,
                null,
                'brevo-smtp',
            );
        }

        $smtpHost = $getenv('SMTP_HOST');
        $smtpPassword = self::smtpPassword($getenv);
        if (is_string($smtpHost) && $smtpHost !== '' && is_string($smtpPassword) && $smtpPassword !== '') {
            $port = $getenv('SMTP_PORT');
            $username = $getenv('SMTP_USERNAME');
            $tlsName = $getenv('SMTP_TLS_NAME');
            $senders['smtp'] = new SmtpEmailSender(
                new StreamSmtpConnector(),
                new SmtpServer(
                    strtolower($smtpHost),
                    is_string($port) && $port !== '' ? self::port($port) : SmtpServer::STARTTLS_PORT,
                    is_string($tlsName) && $tlsName !== '' ? strtolower($tlsName) : null,
                ),
                is_string($username) && $username !== '' ? $username : $from->address->value,
                new ProviderCredential('smtp-relay', $smtpPassword),
                $from,
            );
        }

        $primaryName = self::string($config, 'mail.provider');
        if (!in_array($primaryName, self::PROVIDERS, true)) {
            throw new \InvalidArgumentException('EMAIL_PROVIDER must be "postmark", "resend", "brevo", "brevo-smtp" or "smtp".');
        }
        $failoverName = self::optionalString($config, 'mail.failover_provider');
        if ($failoverName !== null && $failoverName !== 'none' && !in_array($failoverName, self::PROVIDERS, true)) {
            throw new \InvalidArgumentException('EMAIL_FAILOVER_PROVIDER must be "postmark", "resend", "brevo", "brevo-smtp", "smtp", "none" or empty.');
        }
        if ($failoverName === $primaryName) {
            throw new \InvalidArgumentException('EMAIL_FAILOVER_PROVIDER must differ from EMAIL_PROVIDER.');
        }
        if ($failoverName !== null && $failoverName !== 'none' && !isset($senders[$failoverName])) {
            // A named failover that cannot send would silently remove the fallback (M-16).
            throw new \InvalidArgumentException(sprintf('EMAIL_FAILOVER_PROVIDER is "%s" but that provider has no credentials.', $failoverName));
        }

        $primary = $senders[$primaryName] ?? null;
        unset($senders[$primaryName]);
        $secondary = match ($failoverName) {
            null => $senders === [] ? null : array_values($senders)[0],
            'none' => null,
            default => $senders[$failoverName] ?? null,
        };
        if ($primary === null) {
            if ($senders === []) {
                throw new \InvalidArgumentException('No email provider credentials: set POSTMARK_SERVER_TOKEN, RESEND_API_KEY, BREVO_API_KEY, BREVO_SMTP_LOGIN plus BREVO_SMTP_KEY, or SMTP_HOST plus SMTP_PASSWORD.');
            }
            // The chosen primary has no key yet: run on the failover (or the
            // first configured provider) alone.
            $alone = $secondary ?? array_values($senders)[0];

            return $onFailure === null ? $alone : new FailoverEmailSender($alone, null, $onFailure);
        }

        return new FailoverEmailSender($primary, $secondary, $onFailure);
    }

    /**
     * SMTP_PASSWORD_B64 (what the staging deploy agent writes, so passwords
     * with `$`, quotes or `#` survive the env file) wins over SMTP_PASSWORD.
     *
     * @param \Closure(string): (string|false) $getenv
     */
    private static function smtpPassword(\Closure $getenv): string|false
    {
        $encoded = $getenv('SMTP_PASSWORD_B64');
        if (is_string($encoded) && $encoded !== '') {
            $decoded = base64_decode($encoded, true);
            if ($decoded === false || $decoded === '') {
                throw new \InvalidArgumentException('SMTP_PASSWORD_B64 is not valid base64.');
            }

            return $decoded;
        }

        return $getenv('SMTP_PASSWORD');
    }

    private static function port(string $value): int
    {
        if (preg_match('/^[0-9]{1,5}$/', $value) !== 1) {
            throw new \InvalidArgumentException('SMTP_PORT must be a number.');
        }

        return (int) $value;
    }

    /** @param \Closure(string): (string|false) $getenv */
    private static function required(\Closure $getenv, string $name): string
    {
        $value = $getenv($name);
        if (!is_string($value) || $value === '') {
            throw new \InvalidArgumentException($name . ' must be set for the mail worker.');
        }

        return $value;
    }

    private static function string(Configuration $config, string $key): string
    {
        $value = $config->get($key);
        if (!is_string($value)) {
            throw new \InvalidArgumentException(sprintf('Configuration "%s" must be a string.', $key));
        }

        return $value;
    }

    private static function optionalString(Configuration $config, string $key): ?string
    {
        $value = $config->get($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function int(Configuration $config, string $key): int
    {
        $value = $config->get($key);
        if (!is_int($value)) {
            throw new \InvalidArgumentException(sprintf('Configuration "%s" must be an integer.', $key));
        }

        return $value;
    }
}
