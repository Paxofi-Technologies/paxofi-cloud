<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Infrastructure\Email;

use Paxofi\Core\Configuration\Repository;
use PaxofiCloud\Application\Contracts\TransactionalEmailSender;
use PaxofiCloud\Application\Email\FailoverEmailSender;
use PaxofiCloud\Infrastructure\Email\MailWorkerFactory;
use PaxofiCloud\Integration\Email\BrevoAccountQuota;
use PaxofiCloud\Integration\Email\BrevoEmailSender;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Integration\Email\Smtp\SmtpEmailSender;
use PHPUnit\Framework\TestCase;

/** Provider switching (threat model E-1, E-13, E-14). */
final class MailWorkerFactoryTest extends TestCase
{
    private const array SMTP = ['SMTP_HOST' => 'mail.example.ng', 'SMTP_PORT' => '465', 'SMTP_USERNAME' => 'no-reply@paxofi.com', 'SMTP_PASSWORD' => 'relay-pass'];
    private const array BREVO_SMTP = ['BREVO_SMTP_LOGIN' => 'relay@smtp-brevo.com', 'BREVO_SMTP_KEY' => 'xsmtpsib-key'];

    public function testSmtpAloneIsUsedDirectly(): void
    {
        self::assertSame(['smtp'], $this->chain($this->sender('smtp', self::SMTP)));
    }

    public function testSmtpPrimaryFailsOverToAConfiguredApiProvider(): void
    {
        $sender = $this->sender('smtp', self::SMTP + ['POSTMARK_SERVER_TOKEN' => 'pm-token']);

        self::assertInstanceOf(FailoverEmailSender::class, $sender);
        self::assertSame(['smtp', 'postmark'], $this->chain($sender));
    }

    public function testPostmarkPrimaryCanUseSmtpAsItsFallback(): void
    {
        $sender = $this->sender('postmark', self::SMTP + ['POSTMARK_SERVER_TOKEN' => 'pm-token']);

        self::assertSame(['postmark', 'smtp'], $this->chain($sender));
    }

    public function testChosenProviderWithoutCredentialsRunsOnWhatIsConfigured(): void
    {
        self::assertInstanceOf(SmtpEmailSender::class, $this->sender('postmark', self::SMTP));
    }

    public function testSmtpNeedsBothHostAndPassword(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SMTP_HOST plus SMTP_PASSWORD');
        $this->sender('smtp', ['SMTP_HOST' => 'mail.example.ng']);
    }

    public function testSmtpPortOutsideTheTlsPortsIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->sender('smtp', ['SMTP_PORT' => '25'] + self::SMTP);
    }

    public function testSmtpTlsNameIsPassedToTheServer(): void
    {
        $smtp = $this->sender('smtp', ['SMTP_TLS_NAME' => 'Example.ng'] + self::SMTP);
        self::assertInstanceOf(FailoverEmailSender::class, $smtp);
        $smtp = (new \ReflectionProperty($smtp, 'primary'))->getValue($smtp);
        self::assertInstanceOf(SmtpEmailSender::class, $smtp);
        $server = (new \ReflectionProperty($smtp, 'server'))->getValue($smtp);
        self::assertInstanceOf(\PaxofiCloud\Integration\Email\Smtp\SmtpServer::class, $server);
        self::assertSame(['mail.example.ng', 'example.ng'], [$server->host, $server->tlsName]);
    }

    public function testSmtpTlsNameOutsideTheHostsDomainIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->sender('smtp', ['SMTP_TLS_NAME' => 'gmail.com'] + self::SMTP);
    }

    public function testSmtpPasswordWithSpacesIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->sender('smtp', ['SMTP_PASSWORD' => 'has space'] + self::SMTP);
    }

    public function testBase64PasswordFromTheDeployAgentIsDecoded(): void
    {
        $env = ['SMTP_PASSWORD_B64' => base64_encode('pa$$w0rd"#\'x')] + self::SMTP;
        unset($env['SMTP_PASSWORD']);
        $failover = $this->sender('smtp', $env);
        self::assertInstanceOf(FailoverEmailSender::class, $failover);
        $smtp = (new \ReflectionProperty($failover, 'primary'))->getValue($failover);

        self::assertInstanceOf(SmtpEmailSender::class, $smtp);
        $credential = (new \ReflectionProperty($smtp, 'password'))->getValue($smtp);
        self::assertInstanceOf(\PaxofiCloud\Integration\Provider\ProviderCredential::class, $credential);
        self::assertSame('pa$$w0rd"#\'x', $credential->reveal());
    }

    public function testInvalidBase64PasswordIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SMTP_PASSWORD_B64');
        $this->sender('smtp', ['SMTP_PASSWORD_B64' => 'not base64!!'] + self::SMTP);
    }

    public function testUnknownProviderIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"postmark", "resend", "brevo", "brevo-smtp" or "smtp"');
        $this->sender('sendmail', self::SMTP);
    }

    public function testTheBrevoQuotaCheckRunsOnlyWithABrevoApiKey(): void
    {
        $logger = new RecordingLogger();
        self::assertInstanceOf(BrevoAccountQuota::class, MailWorkerFactory::brevoQuota(static fn (string $n): string|false => $n === 'BREVO_API_KEY' ? 'xkeysib-test' : false, $logger));
        self::assertNull(MailWorkerFactory::brevoQuota(static fn (string $n): string|false => getenv('PXC_UNSET_' . $n), $logger));
        self::assertNull(MailWorkerFactory::brevoQuota(static fn (string $n): string|false => $n === 'BREVO_SMTP_KEY' ? 'smtp' : ($n === 'BREVO_API_KEY' ? '' : false), $logger), 'the SMTP relay key cannot read the account');
    }

    public function testBrevoApiIsAProviderOfItsOwn(): void
    {
        $sender = $this->sender('brevo', ['BREVO_API_KEY' => 'xkeysib-key']);
        self::assertInstanceOf(FailoverEmailSender::class, $sender);

        self::assertInstanceOf(BrevoEmailSender::class, (new \ReflectionProperty($sender, 'primary'))->getValue($sender));
        self::assertSame(['brevo'], $this->chain($sender));
    }

    public function testEveryProviderKeepsItsOwnCredentialsSoSwitchingIsOneSetting(): void
    {
        $env = self::SMTP + self::BREVO_SMTP + ['BREVO_API_KEY' => 'xkeysib-key'];

        self::assertSame(['brevo', 'brevo-smtp'], $this->chain($this->sender('brevo', $env)));
        self::assertSame(['brevo-smtp', 'brevo'], $this->chain($this->sender('brevo-smtp', $env)));
        self::assertSame(['smtp', 'brevo'], $this->chain($this->sender('smtp', $env)));
        self::assertSame(['smtp', 'brevo-smtp'], $this->chain($this->sender('smtp', $env, 'brevo-smtp')));
    }

    public function testBrevoSmtpRelayUsesBrevosHostAndItsOwnLogin(): void
    {
        $sender = $this->sender('brevo-smtp', self::SMTP + self::BREVO_SMTP, 'none');
        self::assertInstanceOf(FailoverEmailSender::class, $sender);
        $relay = (new \ReflectionProperty($sender, 'primary'))->getValue($sender);
        self::assertInstanceOf(SmtpEmailSender::class, $relay);
        $server = (new \ReflectionProperty($relay, 'server'))->getValue($relay);
        self::assertInstanceOf(\PaxofiCloud\Integration\Email\Smtp\SmtpServer::class, $server);

        self::assertSame(['smtp-relay.brevo.com', 587], [$server->host, $server->port]);
        self::assertSame('relay@smtp-brevo.com', (new \ReflectionProperty($relay, 'username'))->getValue($relay));
        self::assertSame('brevo-smtp', $relay->name());
    }

    public function testFailoverProviderIsChosenExplicitly(): void
    {
        $env = self::SMTP + ['POSTMARK_SERVER_TOKEN' => 'pm-token', 'BREVO_API_KEY' => 'xkeysib-key'];

        // Without a choice the first other configured provider (postmark) is the fallback.
        self::assertSame(['brevo', 'postmark'], $this->chain($this->sender('brevo', $env)));
        self::assertSame(['brevo', 'smtp'], $this->chain($this->sender('brevo', $env, 'smtp')));
    }

    public function testFailoverCanBeTurnedOff(): void
    {
        $sender = $this->sender('brevo', self::SMTP + ['BREVO_API_KEY' => 'xkeysib-key'], 'none');

        self::assertSame(['brevo'], $this->chain($sender));
    }

    public function testFailoverWithoutCredentialsIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('no credentials');
        $this->sender('smtp', self::SMTP, 'brevo');
    }

    public function testFailoverEqualToThePrimaryIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must differ');
        $this->sender('smtp', self::SMTP, 'smtp');
    }

    public function testUnknownFailoverIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('EMAIL_FAILOVER_PROVIDER must be');
        $this->sender('smtp', self::SMTP, 'sendmail');
    }

    public function testMissingPrimaryRunsOnTheChosenFailover(): void
    {
        $env = self::SMTP + ['POSTMARK_SERVER_TOKEN' => 'pm-token'];

        self::assertInstanceOf(SmtpEmailSender::class, $this->sender('brevo', $env, 'smtp'));
    }

    /** @param array<string, string> $env */
    private function sender(string $provider, array $env, string $failover = ''): TransactionalEmailSender
    {
        $config = new Repository(['mail' => ['provider' => $provider, 'failover_provider' => $failover, 'from_name' => 'PaxofiCloud', 'from_address' => 'no-reply@paxofi.com']]);

        return MailWorkerFactory::sender($config, static fn (string $name): string|false => $env[$name] ?? false);
    }

    /** @return list<string> */
    private function chain(TransactionalEmailSender $sender): array
    {
        self::assertInstanceOf(FailoverEmailSender::class, $sender);
        $names = [];
        foreach (['primary', 'secondary'] as $property) {
            $inner = (new \ReflectionProperty($sender, $property))->getValue($sender);
            if ($inner instanceof TransactionalEmailSender) {
                $names[] = $inner->name();
            }
        }

        return $names;
    }
}
