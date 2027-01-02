<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Email;

use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailMessage;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Domain\Hosting\RenewalReminder;
use PaxofiCloud\Application\Staff\FounderBootstrap;
use PaxofiCloud\Domain\Hosting\StopCause;
use PaxofiCloud\Domain\Staff\StaffRole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EmailTemplatesTest extends TestCase
{
    private const string TOKEN = 'abcdefghijklmnopqrstuvwxyz012345ABCDEFGH';

    public function testVerificationLinkUsesTheConfiguredBaseUrlAndCarriesTheTokenInTheFragment(): void
    {
        $message = (new EmailTemplates('https://cloud.paxofi.com/'))->render(new EmailAddress('ada@example.ng'), 'verify-email', ['name' => 'Ada', 'token' => self::TOKEN], 'outbox1');

        $link = 'https://cloud.paxofi.com/verify-email#token=' . self::TOKEN;
        self::assertStringContainsString($link, $message->textBody);
        self::assertStringContainsString('href="' . $link . '"', $message->htmlBody);
        self::assertSame('verify-email', $message->tag);
        self::assertSame('outbox1', $message->idempotencyKey);
        self::assertStringNotContainsString('?token=', $message->textBody, 'Tokens must never travel in the query string');
    }

    /** Threat model T-25, T-26 (ResetLinkBaseUrlTest). */
    public function testResetLinkUsesTheConfiguredBaseUrlAndCarriesTheTokenInTheFragment(): void
    {
        $message = (new EmailTemplates('https://cloud.paxofi.com/'))->render(new EmailAddress('ada@example.ng'), EmailTemplates::PASSWORD_RESET, ['name' => 'Ada', 'token' => self::TOKEN], 'outbox9');

        $link = 'https://cloud.paxofi.com/reset-password#token=' . self::TOKEN;
        self::assertStringContainsString($link, $message->textBody);
        self::assertStringContainsString('href="' . $link . '"', $message->htmlBody);
        self::assertStringNotContainsString('?token=', $message->textBody, 'Tokens must never travel in the query string');
        self::assertSame(EmailTemplates::PASSWORD_RESET, $message->tag);
        self::assertStringContainsString('expires in 30 minutes', $message->textBody);
        self::assertStringContainsString('two-step verification', $message->textBody);
    }

    public function testTheEmailChangeConfirmationLinkCarriesItsTokenInTheFragment(): void
    {
        $message = (new EmailTemplates('https://cloud.paxofi.com/'))->render(new EmailAddress('ada.new@example.com'), EmailTemplates::EMAIL_CHANGE_CONFIRM, ['name' => 'Ada', 'token' => self::TOKEN], 'k');

        $link = 'https://cloud.paxofi.com/confirm-email-change#token=' . self::TOKEN;
        self::assertStringContainsString($link, $message->textBody);
        self::assertStringContainsString('href="' . $link . '"', $message->htmlBody);
        self::assertStringContainsString('expires in 24 hours', $message->textBody);
        self::assertSame(EmailTemplates::EMAIL_CHANGE_CONFIRM, $message->tag);
    }

    public function testTheOldAddressGetsAnUndoLinkAndOnlyAMaskedNewAddress(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com');
        $message = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::EMAIL_CHANGED, ['name' => 'Ada', 'token' => self::TOKEN, 'new_email' => 'a***@e***.com', 'device' => 'Firefox on Windows', 'location' => 'Lagos, NG', 'ip' => '198.51.100.7', 'time' => '2026-12-20T09:00:00+00:00'], 'k');

        $link = 'https://cloud.paxofi.com/revert-email-change#token=' . self::TOKEN;
        self::assertStringContainsString($link, $message->textBody);
        self::assertStringContainsString('a***@e***.com', $message->textBody);
        self::assertStringContainsString('Undo this change', $message->htmlBody);

        $this->expectException(\InvalidArgumentException::class);
        $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::EMAIL_CHANGED, ['name' => 'Ada', 'token' => self::TOKEN, 'new_email' => 'thief@example.com'], 'k');
    }

    public function testASupportResetEmailNamesTheTimeAndCarriesACancelLink(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com');
        $message = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::MFA_RESET_SCHEDULED, ['name' => 'Ada', 'token' => self::TOKEN, 'effective_at' => '2026-12-21T09:00:00Z'], 'k');

        $link = 'https://cloud.paxofi.com/cancel-mfa-reset#token=' . self::TOKEN;
        self::assertStringContainsString($link, $message->textBody);
        self::assertStringContainsString('href="' . $link . '"', $message->htmlBody);
        self::assertStringContainsString('Cancel this', $message->htmlBody);
        self::assertStringNotContainsString('Unknown', $message->textBody);
        self::assertSame(EmailTemplates::MFA_RESET_SCHEDULED, $message->tag);

        $this->expectException(\InvalidArgumentException::class);
        $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::MFA_RESET_SCHEDULED, ['name' => 'Ada', 'token' => self::TOKEN, 'effective_at' => 'soon'], 'k');
    }

    public function testTheResetOutcomesHaveTheirOwnSecurityNotices(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com');
        foreach (['mfa_reset_cancelled' => 'was cancelled', 'mfa_reset_completed' => 'every other device was signed out'] as $change => $words) {
            $message = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::SECURITY_CHANGE, ['name' => 'Ada', 'change' => $change], 'k');
            self::assertStringContainsString($words, $message->textBody, $change);
        }
    }

    public function testTheAccountExistsEmailLinksToThePasswordResetPage(): void
    {
        $message = (new EmailTemplates('https://cloud.paxofi.com'))->render(new EmailAddress('ada@example.ng'), EmailTemplates::ACCOUNT_EXISTS, ['name' => 'Ada'], 'k');

        self::assertStringContainsString('Forgot your password? https://cloud.paxofi.com/reset-password', $message->textBody);
    }

    public function testAPasswordResetHasItsOwnSecurityNotice(): void
    {
        $message = (new EmailTemplates('https://cloud.paxofi.com'))->render(new EmailAddress('ada@example.ng'), EmailTemplates::SECURITY_CHANGE, ['name' => 'Ada', 'change' => 'password_reset'], 'k');

        self::assertStringContainsString('Your password was reset and every device was signed out of your account.', $message->textBody);
    }

    /** M-05: a customer-controlled name cannot inject markup or a link. */
    public function testNameIsReducedToPlainLettersAndEscaped(): void
    {
        $message = (new EmailTemplates('https://cloud.paxofi.com'))->render(
            new EmailAddress('ada@example.ng'),
            'account-exists',
            ['name' => '<script>alert(1)</script> Visit https://evil.example "now"'],
            'outbox2',
        );

        foreach ([$message->textBody, $message->htmlBody] as $body) {
            self::assertStringNotContainsString('<script', $body);
            self::assertStringNotContainsString('evil.example', $body);
            self::assertStringNotContainsString('https://evil', $body);
        }
    }

    public function testOverlongOrEmptyNamesFallBackToAGenericGreeting(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com');
        $to = new EmailAddress('ada@example.ng');

        self::assertStringStartsWith('Hi there,', $templates->render($to, 'account-exists', ['name' => str_repeat('a', 60)], 'k')->textBody);
        self::assertStringStartsWith('Hi there,', $templates->render($to, 'account-exists', ['name' => '12345'], 'k')->textBody);
        self::assertStringStartsWith("Hi Ọlá Àdé,", $templates->render($to, 'account-exists', ['name' => 'Ọlá  Àdé'], 'k')->textBody);
    }

    /** @return iterable<string, array{string}> */
    public static function badBaseUrls(): iterable
    {
        yield 'plain http' => ['http://cloud.paxofi.com'];
        yield 'credentials' => ['https://user:pass@cloud.paxofi.com'];
        yield 'query' => ['https://cloud.paxofi.com/?x=1'];
        yield 'not a url' => ['cloud.paxofi.com'];
    }

    #[DataProvider('badBaseUrls')]
    public function testBaseUrlMustBeHttps(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new EmailTemplates($url);
    }

    public function testLocalDevelopmentMayUseHttpOnLoopback(): void
    {
        $message = (new EmailTemplates('http://127.0.0.1:8080'))->render(new EmailAddress('a@b.ng'), 'verify-email', ['token' => self::TOKEN], 'k');
        self::assertStringContainsString('http://127.0.0.1:8080/verify-email#token=', $message->textBody);
    }

    public function testUnknownTemplateAndMalformedTokenAreRefused(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com');
        $to = new EmailAddress('a@b.ng');

        try {
            $templates->render($to, 'password-reset-v0', [], 'k');
            self::fail('Unknown template rendered');
        } catch (\InvalidArgumentException) {
        }

        $this->expectException(\InvalidArgumentException::class);
        $templates->render($to, 'verify-email', ['token' => 'short"><a href=x>'], 'k');
    }

    public function testAnAutomaticRefundSaysNoStaffMemberAskedForIt(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', adminUrl: 'https://admin.paxofi.com');
        $parameters = ['name' => 'Bola', 'event' => 'requested', 'invoice' => 'PXC-2026-000042', 'amount_minor' => '2150000', 'currency' => 'NGN',
            'destination' => 'gateway', 'reason' => 'provisioning_failed', 'actor_name' => ''];
        $to = new EmailAddress('billing@example.ng');

        self::assertStringContainsString('Staff member: none (automatic refund of lines that could not be delivered).', $templates->render($to, EmailTemplates::BILLING_REFUND, $parameters + ['automatic' => '1'], 'k1')->textBody);
        self::assertStringContainsString('Staff member: not recorded.', $templates->render($to, EmailTemplates::BILLING_REFUND, $parameters + ['automatic' => '0'], 'k2')->textBody, 'the reason alone does not make it automatic');
    }

    public function testSignInAlertsShowDeviceLocationIpAndNigerianTime(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com');
        $parameters = ['name' => 'Ada', 'device' => 'Safari 17 on iOS 17.6 (mobile)', 'location' => 'Ikeja, Lagos, Nigeria', 'ip' => '203.0.113.9', 'time' => '2026-10-18T08:43:00Z'];

        $normal = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::SIGN_IN_ALERT, $parameters, 'k1');
        $new = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::NEW_DEVICE_ALERT, $parameters, 'k2');

        self::assertSame('You signed in to PaxofiCloud', $normal->subject);
        self::assertSame('New device signed in to your PaxofiCloud account', $new->subject);
        foreach ([$normal->textBody, $normal->htmlBody, $new->textBody, $new->htmlBody] as $body) {
            self::assertStringContainsString('Safari 17 on iOS 17.6 (mobile)', $body);
            self::assertStringContainsString('Ikeja, Lagos, Nigeria (approximate)', $body);
            self::assertStringContainsString('203.0.113.9', $body);
            self::assertStringContainsString('18 Oct 2026, 09:43 WAT', $body);
            self::assertStringContainsString('https://cloud.paxofi.com/security', $body);
        }
        self::assertStringContainsString('have not seen before', $new->textBody);
    }

    public function testAlertParametersThatDoNotMatchTheirPatternShowAsUnknown(): void
    {
        $message = (new EmailTemplates('https://cloud.paxofi.com'))->render(new EmailAddress('ada@example.ng'), EmailTemplates::NEW_DEVICE_ALERT, [
            'name' => 'Ada',
            'device' => '<a href="https://evil.example">Chrome</a>',
            'location' => 'evil.example',
            'ip' => '999.1.1.1',
            'time' => 'yesterday',
        ], 'k');

        self::assertStringNotContainsString('evil.example', $message->textBody . $message->htmlBody, 'T-53');
        self::assertSame(4, substr_count($message->textBody, ': Unknown'));
        self::assertSame(1, preg_match_all('/href="https?:/', $message->htmlBody), 'one link only: the Security page');
    }

    public function testSecurityChangeAndAttemptsAlerts(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com');
        $base = ['name' => 'Ada', 'device' => 'Chrome 129 on Windows (desktop)', 'location' => '', 'ip' => '198.51.100.7', 'time' => '2026-10-18T23:30:00Z'];

        $change = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::SECURITY_CHANGE, $base + ['change' => 'mfa_disabled'], 'k1');
        self::assertStringContainsString('Two-step verification was turned off.', $change->textBody);
        self::assertStringContainsString('19 Oct 2026, 00:30 WAT', $change->textBody, 'shown in Nigerian time, across midnight');
        self::assertStringContainsString('Location: Unknown', $change->textBody);
        $city = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::SIGN_IN_ALERT, ['location' => "St. John's, Newfoundland, Canada"] + $base, 'k4');
        self::assertStringContainsString("St. John's, Newfoundland, Canada (approximate)", $city->textBody);

        $attempts = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::SIGN_IN_ATTEMPTS_ALERT, $base + ['attempts' => '11'], 'k2');
        self::assertStringContainsString('There were 11 unsuccessful attempts', $attempts->textBody);

        $this->expectException(\InvalidArgumentException::class);
        $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::SECURITY_CHANGE, $base + ['change' => 'password_changed_by_attacker'], 'k3');
    }

    /** §6.17: the staff invitation links to the admin origin, token in the fragment; no admin origin, no invitation. */
    public function testStaffInvitationLinksToTheAdminOriginWithTheTokenInTheFragment(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com/');
        $message = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::STAFF_INVITATION, ['name' => 'Ada', 'token' => self::TOKEN], 'k1');

        self::assertStringContainsString('https://admin.paxofi.com/enrol#token=' . self::TOKEN, $message->textBody);
        self::assertStringContainsString('href="https://admin.paxofi.com/enrol#token=' . self::TOKEN . '"', $message->htmlBody);
        self::assertStringNotContainsString('cloud.paxofi.com', $message->textBody);
        self::assertStringContainsString('choose a password and add an authenticator app', $message->textBody);

        $this->expectException(\InvalidArgumentException::class);
        (new EmailTemplates('https://cloud.paxofi.com'))->render(new EmailAddress('ada@example.ng'), EmailTemplates::STAFF_INVITATION, ['name' => 'Ada', 'token' => self::TOKEN], 'k2');
    }

    /** §6.30: the reset email says it was a reset and links to the admin origin with the token in the fragment. */
    public function testStaffSignInResetSaysItWasAResetAndLinksToSetup(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com/');
        $message = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::STAFF_SIGN_IN_RESET, ['name' => 'Ada Lovelace', 'token' => self::TOKEN], 'k1');

        self::assertSame('Your PaxofiCloud admin sign-in was reset', $message->subject);
        self::assertStringContainsString('https://admin.paxofi.com/enrol#token=' . self::TOKEN, $message->textBody);
        self::assertStringContainsString('If you did not ask for this reset, tell the security team now.', $message->textBody);
        self::assertStringContainsString('Hi Ada Lovelace,', $message->textBody);

        $this->expectException(\InvalidArgumentException::class);
        (new EmailTemplates('https://cloud.paxofi.com'))->render(new EmailAddress('ada@example.ng'), EmailTemplates::STAFF_SIGN_IN_RESET, ['name' => 'Ada', 'token' => self::TOKEN], 'k2');
    }

    /** §6.36: a reset from the Staff page says so, and every admin reads who did it. */
    public function testAResetFromTheStaffPageNamesWhoDidIt(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');
        $to = new EmailAddress('ada@example.ng');
        $reset = $templates->render($to, EmailTemplates::STAFF_SIGN_IN_RESET, ['name' => 'Bob', 'token' => self::TOKEN, 'by' => 'admin'], 'k');
        self::assertStringContainsString('An admin reset your PaxofiCloud admin sign-in', $reset->textBody);
        $notice = $templates->render($to, EmailTemplates::STAFF_SIGN_IN_RESET_NOTICE, ['name' => 'Ada', 'staff_name' => 'Bob <b>Smith</b>', 'by_name' => 'Eve Admin'], 'k');
        self::assertStringContainsString('Eve Admin reset the PaxofiCloud admin sign-in of Bob bSmithb.', $notice->textBody);
        self::assertStringNotContainsString('<b>', $notice->htmlBody);
        self::assertStringContainsString('href="https://admin.paxofi.com/staff"', $notice->htmlBody);
    }

    public function testAdminUrlMustBeHttpsToo(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'http://admin.paxofi.com');
    }

    public function testStaffActivatedAlertNamesTheNewMemberSafely(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');
        $message = $templates->render(new EmailAddress('sec@example.ng'), EmailTemplates::STAFF_ACTIVATED, ['name' => 'Ada', 'staff_name' => 'Bob <script>Builder</script>'], 'k3');

        self::assertStringContainsString('Bob scriptBuilderscript finished setting up their sign-in', $message->textBody);
        self::assertStringNotContainsString('<script>', $message->htmlBody);
        self::assertStringContainsString('href="https://admin.paxofi.com/staff"', $message->htmlBody);
    }

    /** §6.23: names the roles in plain words; an unknown role is refused rather than printed. */
    public function testStaffRolesAddedNamesTheRoles(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');
        $message = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::STAFF_ROLES_ADDED, ['name' => 'Ada', 'roles' => 'catalogue'], 'k5');

        self::assertSame('Roles were added to your staff account', $message->subject);
        self::assertStringContainsString('Catalogue (products, prices and provider costs)', $message->textBody);
        self::assertStringContainsString('href="https://admin.paxofi.com/staff"', $message->htmlBody);

        $this->expectException(\InvalidArgumentException::class);
        $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::STAFF_ROLES_ADDED, ['name' => 'Ada', 'roles' => 'owner'], 'k6');
    }

    /** The founder bootstrap's own grants render (a missing label dead-lettered this notice on staging). */
    public function testStaffRolesAddedRendersTheFounderRoles(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');
        $roles = implode(',', array_map(static fn (StaffRole $r): string => $r->value, FounderBootstrap::FOUNDER_ROLES));
        $message = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::STAFF_ROLES_ADDED, ['name' => 'Ada', 'roles' => $roles], 'k7');

        self::assertStringContainsString('Catalogue (products, prices and provider costs), Provisioning operator (', $message->textBody);
    }

    /** Every staff role has a plain-language name, so any grant can be named in a notice. */
    public function testEveryStaffRoleHasALabel(): void
    {
        foreach (StaffRole::cases() as $role) {
            self::assertArrayHasKey($role->value, EmailTemplates::ROLE_LABELS, $role->value);
        }
        self::assertCount(count(StaffRole::cases()), EmailTemplates::ROLE_LABELS);
    }

    /** §6.25: staff session changes say what happened, from where, and link only to the admin sign-in page. */
    public function testStaffSecurityChangeDescribesTheChangeAndWhereItCameFrom(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');
        $parameters = ['name' => 'Bob', 'device' => 'Chrome 146 on Windows (desktop)', 'location' => 'Ikeja, Lagos, Nigeria', 'ip' => '203.0.113.45', 'time' => '2026-10-24T15:00:00Z'];

        $forced = $templates->render(new EmailAddress('bob@example.ng'), EmailTemplates::STAFF_SECURITY_CHANGE, ['change' => 'sessions_ended_by_manager'] + $parameters, 'k7');
        self::assertSame('Admin security settings changed on your PaxofiCloud staff account', $forced->subject);
        self::assertStringContainsString('A security administrator signed your admin account out on every device.', $forced->textBody);
        self::assertStringContainsString('Done from: Chrome 146 on Windows (desktop)', $forced->textBody);
        self::assertStringContainsString('Time: 24 Oct 2026, 16:00 WAT', $forced->textBody);
        self::assertStringContainsString('href="https://admin.paxofi.com/account"', $forced->htmlBody);
        self::assertStringNotContainsString('href="https://cloud.paxofi.com', $forced->htmlBody, 'staff mail never links to the customer site');

        $own = $templates->render(new EmailAddress('bob@example.ng'), EmailTemplates::STAFF_SECURITY_CHANGE, ['change' => 'other_sessions_revoked', 'device' => '<b>x</b>'] + $parameters, 'k8');
        self::assertStringContainsString('All other devices were signed out of your admin account.', $own->textBody);
        self::assertStringContainsString('Device: Unknown', $own->textBody, 'unexpected text is never printed');

        $this->expectException(\InvalidArgumentException::class);
        $templates->render(new EmailAddress('bob@example.ng'), EmailTemplates::STAFF_SECURITY_CHANGE, ['change' => 'mfa_disabled'] + $parameters, 'k9');
    }

    /** §6.20: the code, the device signing in, where the code may be typed; no link, code not in the subject. */
    public function testStaffSignInCodeNamesTheDeviceAndTheOnlyPlaceToTypeIt(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');
        $message = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::STAFF_SIGN_IN_CODE, [
            'name' => 'Ada',
            'code' => '042917',
            'device' => 'Chrome 146 on Windows (desktop)',
            'location' => 'Lagos, Nigeria',
            'ip' => '102.89.1.2',
            'time' => '2026-10-19T08:30:00Z',
        ], 'k4');

        self::assertSame('Your PaxofiCloud admin sign-in code', $message->subject);
        self::assertStringContainsString("\n042917\n", $message->textBody);
        self::assertStringContainsString('>042917</p>', $message->htmlBody);
        self::assertStringContainsString('Device: Chrome 146 on Windows (desktop)', $message->textBody);
        self::assertStringContainsString('Location: Lagos, Nigeria (approximate)', $message->textBody);
        self::assertStringContainsString('IP address: 102.89.1.2', $message->textBody);
        self::assertStringContainsString('Time: 19 Oct 2026, 09:30 WAT', $message->textBody);
        self::assertStringContainsString('Only type this code on admin.paxofi.com', $message->textBody);
        self::assertStringNotContainsString('href="http', $message->htmlBody);

        $this->expectException(\InvalidArgumentException::class);
        $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::STAFF_SIGN_IN_CODE, ['name' => 'Ada', 'code' => '12345<'], 'k5');
    }

    /** DR-8 / DR-9: price sync alerts name the provider, a fixed problem and the time, and link only to the admin console. */
    public function testPriceSyncProblemAlert(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');

        $message = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::PRICE_SYNC_PROBLEM, [
            'name' => 'Ada', 'provider' => 'domainnameapi', 'problem' => 'credential_refused', 'time' => '2026-10-24T01:30:00Z',
        ], 'k3');

        self::assertSame('Price sync needs attention: DomainNameAPI (domain registrar)', $message->subject);
        self::assertStringContainsString('refused our API credential', $message->textBody);
        self::assertStringContainsString('24 Oct 2026, 02:30 WAT', $message->textBody);
        self::assertStringContainsString('https://admin.paxofi.com/providers', $message->textBody);

        $this->expectException(\InvalidArgumentException::class);
        $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::PRICE_SYNC_PROBLEM, ['provider' => 'domainnameapi', 'problem' => '<script>'], 'k4');
    }

    /** E-17, M-33: the delivery alert names the source, a fixed problem with counts and the time, and links to the admin console. */
    public function testEmailDeliveryProblemAlert(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');

        $message = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::EMAIL_DELIVERY_PROBLEM, [
            'name' => 'Ada', 'problem' => 'hard_bounces', 'source' => 'brevo', 'affected' => '7', 'sent' => '120', 'time' => '2026-12-12T10:00:00Z',
        ], 'k6');

        self::assertSame('Email delivery needs attention: Brevo', $message->subject);
        self::assertStringContainsString('7 of 120 messages', $message->textBody);
        self::assertStringContainsString('12 Dec 2026, 11:00 WAT', $message->textBody);
        self::assertStringContainsString('https://admin.paxofi.com/email-delivery', $message->textBody);
        self::assertStringContainsString('7 of 120 messages', $message->htmlBody);

        $quota = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::EMAIL_DELIVERY_PROBLEM, [
            'name' => 'Ada', 'problem' => 'quota_exhausted', 'source' => 'brevo', 'affected' => '0', 'sent' => '0', 'time' => '2026-12-12T10:00:00Z',
        ], 'k7');
        self::assertStringContainsString('out of email credits', $quota->textBody);

        $low = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::EMAIL_DELIVERY_PROBLEM, [
            'name' => 'Ada', 'problem' => 'quota_low', 'source' => 'brevo', 'affected' => '840', 'sent' => '0', 'time' => '2026-12-12T10:00:00Z',
        ], 'k7b');
        self::assertStringContainsString('only 840 email credits left', $low->textBody);
        self::assertStringContainsString('only 840 email credits left', $low->htmlBody);

        foreach ([
            ['problem' => '<script>', 'source' => 'brevo', 'affected' => '1', 'sent' => '1'],
            ['problem' => 'complaints', 'source' => 'smtp', 'affected' => '1', 'sent' => '1'],
            ['problem' => 'complaints', 'source' => 'brevo', 'affected' => '1<b>', 'sent' => '1'],
        ] as $i => $bad) {
            try {
                $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::EMAIL_DELIVERY_PROBLEM, $bad + ['name' => 'Ada', 'time' => '2026-12-12T10:00:00Z'], 'k8' . $i);
                self::fail('rendered an alert it should refuse');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /** Provisioning PV-43, PV-T28: the order alert carries the order number, fixed codes and the Orders link only. */
    public function testOrderNeedsStaffAlert(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');
        $base = ['name' => 'Olu', 'order' => 'PXO-2026-000042', 'time' => '2026-12-12T10:00:00Z'];

        $job = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::ORDER_NEEDS_STAFF, $base + [
            'alert' => 'job', 'kind' => 'domain_register', 'code' => 'loss_hold', 'uncertain' => '0',
        ], 'k1');
        self::assertSame('Order PXO-2026-000042 needs staff', $job->subject);
        self::assertStringContainsString('A domain registration on order PXO-2026-000042 needs staff (code loss_hold).', $job->textBody);
        self::assertStringContainsString('https://admin.paxofi.com/orders', $job->textBody);
        self::assertStringContainsString('12 Dec 2026, 11:00 WAT', $job->textBody);
        self::assertStringNotContainsString('already have been bought', $job->textBody);
        self::assertStringContainsString('PXO-2026-000042', $job->htmlBody);

        $uncertain = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::ORDER_NEEDS_STAFF, $base + [
            'alert' => 'job', 'kind' => 'domain_register', 'code' => 'registration_unconfirmed', 'uncertain' => '1',
        ], 'k2');
        self::assertStringContainsString('check the registrar account before acting', $uncertain->textBody);

        $compensation = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::ORDER_NEEDS_STAFF, $base + [
            'alert' => 'compensation', 'kind' => '', 'code' => 'refund_exists', 'uncertain' => '0',
        ], 'k3');
        self::assertStringContainsString('automatic refund of undelivered lines on order PXO-2026-000042', $compensation->textBody);

        $held = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::ORDER_NEEDS_STAFF, $base + [
            'alert' => 'fraud_hold', 'kind' => '', 'code' => 'flagged_for_review', 'uncertain' => '0',
        ], 'k3b');
        self::assertSame('Order PXO-2026-000042 needs staff', $held->subject);
        self::assertStringContainsString('Order PXO-2026-000042 was paid but is held for review before delivery (code flagged_for_review).', $held->textBody);
        self::assertStringContainsString('release it for delivery or cancel and refund it in full', $held->textBody, 'PV-69: both ways forward, no reason');

        $privacy = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::ORDER_NEEDS_STAFF, $base + [
            'alert' => 'privacy_change', 'kind' => '', 'code' => 'privacy_refused', 'uncertain' => '0',
        ], 'k3c');
        self::assertStringContainsString('A WHOIS privacy change for a domain on order PXO-2026-000042 needs staff (code privacy_refused).', $privacy->textBody);

        $restore = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::ORDER_NEEDS_STAFF, $base + [
            'alert' => 'restore_request', 'kind' => '', 'code' => 'restore_requested', 'uncertain' => '0',
        ], 'k3d');
        self::assertStringContainsString('A customer asked us to restore an expired domain on order PXO-2026-000042 (code restore_requested).', $restore->textBody, 'PV-231: the order and the code only');

        foreach ([
            ['alert' => 'job', 'kind' => 'domain_register', 'code' => 'loss_hold', 'order' => 'example.ng'],
            ['alert' => 'job', 'kind' => 'domain_register', 'code' => 'Provider said <b>no</b>'],
            ['alert' => 'job', 'kind' => 'vps_create', 'code' => 'loss_hold'],
            ['alert' => 'other', 'kind' => '', 'code' => 'loss_hold'],
        ] as $i => $bad) {
            try {
                $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::ORDER_NEEDS_STAFF, $bad + $base + ['uncertain' => '0'], 'k4' . $i);
                self::fail('rendered an order alert it should refuse');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /** Provisioning PV-45, PV-70: the daily summary gives counts, the oldest time and held orders. */
    public function testOrderJobsWaitingSummary(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');

        $summary = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::ORDER_JOBS_WAITING, [
            'name' => 'Olu', 'waiting' => '3', 'uncertain' => '1', 'since' => '2026-12-11T09:30:00Z',
        ], 'k1');
        self::assertSame('Provisioning jobs waiting for staff: 3', $summary->subject);
        self::assertStringContainsString('3 provisioning jobs are waiting for staff, the oldest since 11 Dec 2026, 10:30 WAT.', $summary->textBody);
        self::assertStringContainsString('1 of them may already have been bought', $summary->textBody);
        self::assertStringContainsString('https://admin.paxofi.com/orders', $summary->textBody);

        $one = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::ORDER_JOBS_WAITING, [
            'name' => 'Olu', 'waiting' => '1', 'uncertain' => '0', 'since' => '2026-12-11T09:30:00Z',
        ], 'k2');
        self::assertStringContainsString('1 provisioning job is waiting', $one->textBody);
        self::assertStringNotContainsString('already have been bought', $one->textBody);

        $both = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::ORDER_JOBS_WAITING, [
            'name' => 'Olu', 'waiting' => '1', 'uncertain' => '0', 'since' => '2026-12-11T09:30:00Z', 'held' => '2',
        ], 'k2b');
        self::assertStringContainsString('1 provisioning job is waiting for staff, the oldest since 11 Dec 2026, 10:30 WAT. 2 paid orders are held for review', $both->textBody);

        $heldOnly = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::ORDER_JOBS_WAITING, [
            'name' => 'Olu', 'waiting' => '0', 'uncertain' => '0', 'since' => '', 'held' => '1',
        ], 'k2c');
        self::assertSame('Orders held for review: 1', $heldOnly->subject, 'PV-70');
        self::assertStringContainsString('1 paid order is held for review: release or cancel and refund.', $heldOnly->textBody);
        self::assertStringNotContainsString('provisioning job', $heldOnly->textBody);

        // PV-308: domains not read for three days, counted only.
        $unreadOnly = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::ORDER_JOBS_WAITING, [
            'name' => 'Olu', 'waiting' => '0', 'uncertain' => '0', 'since' => '', 'held' => '0', 'unread' => '4',
        ], 'k2e');
        self::assertSame('Domains not read from their registrar: 4', $unreadOnly->subject);
        self::assertStringContainsString('4 domains have not been read from their registrar for three days or more', $unreadOnly->textBody);
        self::assertStringNotContainsString('held for review', $unreadOnly->textBody);

        // PV-354: dangling-DNS counts, counted only.
        $dns = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::ORDER_JOBS_WAITING, [
            'name' => 'Olu', 'waiting' => '0', 'uncertain' => '0', 'since' => '', 'flagged' => '1', 'stale_zones' => '2',
        ], 'k2f');
        self::assertSame('DNS clean-up needs a look: 3', $dns->subject);
        self::assertStringContainsString('1 DNS record points at a PaxofiCloud name that is not in use.', $dns->textBody);
        self::assertStringContainsString('2 DNS zones of domains that left us more than 30 days ago could not be removed', $dns->textBody);

        foreach ([['waiting' => '0', 'held' => '0'], ['waiting' => '1', 'held' => 'x'], ['waiting' => '0', 'held' => '0', 'unread' => '-1'], ['waiting' => '0', 'flagged' => 'x']] as $i => $bad) {
            try {
                $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::ORDER_JOBS_WAITING, $bad + ['name' => 'Olu', 'uncertain' => '0', 'since' => '2026-12-11T09:30:00Z'], 'k2d' . $i);
                self::fail('rendered a summary it should refuse');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::ORDER_JOBS_WAITING, ['name' => 'Olu', 'waiting' => 'many', 'uncertain' => '0', 'since' => ''], 'k3');
    }

    /** Provisioning PV-55: the registrar pause names the registrar and the pause only. */
    public function testRegistrarUnavailableAlert(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');

        $message = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::REGISTRAR_UNAVAILABLE, [
            'name' => 'Olu', 'registrar' => 'go54', 'minutes' => '5', 'time' => '2026-12-12T10:00:00Z',
        ], 'k1');
        self::assertSame('Registrations paused: go54 (Whogohost)', $message->subject);
        self::assertStringContainsString('paused for 5 minutes (12 Dec 2026, 11:00 WAT)', $message->textBody);
        self::assertStringContainsString('keep their attempts', $message->textBody);
        self::assertStringContainsString('https://admin.paxofi.com/orders', $message->textBody);

        foreach ([['registrar' => 'connectreseller', 'minutes' => '5'], ['registrar' => 'go54', 'minutes' => '0'], ['registrar' => 'go54', 'minutes' => '5<b>']] as $i => $bad) {
            try {
                $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::REGISTRAR_UNAVAILABLE, $bad + ['name' => 'Olu', 'time' => '2026-12-12T10:00:00Z'], 'k2' . $i);
                self::fail('rendered a registrar alert it should refuse');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /** Provisioning PV-319: both registrars and the time only. */
    public function testRegistrarFailoverAlert(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');

        $message = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::REGISTRAR_FAILOVER, [
            'name' => 'Olu', 'from' => 'domainnameapi', 'to' => 'namecheap', 'time' => '2026-12-21T10:00:00Z',
        ], 'k1');
        self::assertSame('Registrations moved from DomainNameAPI to Namecheap', $message->subject);
        self::assertStringContainsString('DomainNameAPI is not answering, so a paid registration was moved to Namecheap (21 Dec 2026, 11:00 WAT)', $message->textBody);
        self::assertStringContainsString('costs no more than the customer paid', $message->textBody);
        self::assertStringContainsString('https://admin.paxofi.com/orders', $message->textBody);

        foreach ([['from' => 'connectreseller'], ['to' => 'name<b>cheap'], ['to' => 'domainnameapi']] as $i => $bad) {
            try {
                $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::REGISTRAR_FAILOVER, $bad + [
                    'name' => 'Olu', 'from' => 'domainnameapi', 'to' => 'namecheap', 'time' => '2026-12-21T10:00:00Z',
                ], 'k2' . $i);
                self::fail('rendered a failover alert it should refuse');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /** Provisioning PV-306, PV-307: the domain, its registrar and dates only. */
    public function testDomainRegistryAlerts(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');

        $gone = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::DOMAIN_NOT_AT_REGISTRAR, ['name' => 'Olu', 'domain' => 'example.com', 'registrar' => 'namecheap'], 'k1');
        self::assertSame('example.com is no longer in our Namecheap account', $gone->subject);
        self::assertStringContainsString('twice, at least 12 hours apart', $gone->textBody);
        self::assertStringContainsString('https://admin.paxofi.com/orders', $gone->textBody);

        $differs = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::DOMAIN_EXPIRY_DIFFERS, [
            'name' => 'Olu', 'domain' => 'example.com', 'registrar' => 'dynadot', 'ours' => '2027-12-20', 'registry' => '2028-12-20',
        ], 'k2');
        self::assertSame('Expiry differs at Dynadot: example.com', $differs->subject);
        self::assertStringContainsString('expires on 20 Dec 2028; we hold 20 Dec 2027', $differs->textBody);
        self::assertStringContainsString('never recorded as a renewal', $differs->textBody);

        // THREAT-MODEL-EXISTING-DOMAINS.md ED-27.
        $unpaid = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::DOMAIN_RENEWED_UNPAID, [
            'name' => 'Olu', 'domain' => 'example.com', 'registrar' => 'dynadot', 'ours' => '2027-12-20', 'registry' => '2028-12-20',
        ], 'k2b');
        self::assertSame('Renewed without payment: example.com', $unpaid->subject);
        self::assertStringContainsString('expired on 20 Dec 2027 and now expires on 20 Dec 2028', $unpaid->textBody);
        self::assertStringContainsString('https://admin.paxofi.com/existing-domains', $unpaid->textBody);

        foreach ([
            [EmailTemplates::DOMAIN_NOT_AT_REGISTRAR, ['domain' => 'not a domain']],
            [EmailTemplates::DOMAIN_NOT_AT_REGISTRAR, ['registrar' => 'connectreseller']],
            [EmailTemplates::DOMAIN_EXPIRY_DIFFERS, ['ours' => '2027-02-30']],
            [EmailTemplates::DOMAIN_EXPIRY_DIFFERS, ['registry' => '']],
        ] as $i => [$template, $bad]) {
            try {
                $templates->render(new EmailAddress('olu@example.ng'), $template, $bad + [
                    'name' => 'Olu', 'domain' => 'example.com', 'registrar' => 'dynadot', 'ours' => '2027-12-20', 'registry' => '2028-12-20',
                ], 'k3' . $i);
                self::fail('rendered a domain alert it should refuse');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /** THREAT-MODEL-OPERATING-SWITCHES.md OS-11: switch, registrar, action and time only; never a reason or a person. */
    public function testOperatingSwitchChangedAlert(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');

        $on = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::OPERATING_SWITCH_CHANGED, [
            'name' => 'Olu', 'switch' => 'renewals', 'scope' => 'namecheap', 'action' => 'turned_on', 'time' => '2026-12-20T10:00:00Z',
        ], 'k1');
        self::assertStringStartsWith('Operating switch changed: ', $on->subject);
        self::assertStringContainsString('was turned ON (20 Dec 2026, 11:00 WAT)', $on->textBody);
        self::assertStringContainsString('approved by a second person', $on->textBody);
        self::assertStringContainsString('https://admin.paxofi.com/switches', $on->textBody);

        $requested = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::OPERATING_SWITCH_CHANGED, [
            'name' => 'Olu', 'switch' => 'registrar_writes', 'scope' => '', 'action' => 'requested', 'time' => '2026-12-20T10:00:00Z',
        ], 'k2');
        self::assertStringContainsString('asked to be turned ON', $requested->textBody);
        self::assertStringNotContainsString(' at ', explode("\n", trim($requested->textBody))[2] ?? '');

        $cancelled = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::OPERATING_SWITCH_CHANGED, [
            'name' => 'Olu', 'switch' => 'transfers_in', 'scope' => 'domainnameapi', 'action' => 'request_cancelled', 'time' => '2026-12-20T10:00:00Z',
        ], 'k3');
        self::assertStringContainsString('request to turn on was withdrawn', $cancelled->textBody);

        foreach ([['switch' => 'self_destruct'], ['scope' => 'name<b>cheap'], ['action' => 'exploded']] as $i => $bad) {
            try {
                $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::OPERATING_SWITCH_CHANGED, $bad + [
                    'name' => 'Olu', 'switch' => 'renewals', 'scope' => 'namecheap', 'action' => 'turned_off', 'time' => '2026-12-20T10:00:00Z',
                ], 'k4' . $i);
                self::fail('rendered a switch alert it should refuse');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /** OS-14, OS-16: the "New domain orders" alert names the setting. */
    public function testNewOrderSettingAlert(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');
        $text = static fn (string $action, string $level, string $scope = 'go54-ng'): string => $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::OPERATING_SWITCH_CHANGED, [
            'name' => 'Olu', 'switch' => 'new_orders', 'scope' => $scope, 'action' => $action, 'level' => $level, 'time' => '2026-12-24T10:00:00Z',
        ], 'k-' . $action)->textBody;

        self::assertStringContainsString('New domain orders at go54 (Whogohost), Nigerian extensions was set to Paused (24 Dec 2026, 11:00 WAT). It took effect at once.', $text('set', 'paused'));
        self::assertStringContainsString('New domain orders at Dynadot was asked to be set to Backup only', $text('requested', 'backup', 'dynadot'));
        self::assertStringContainsString('was set to On', $text('approved', 'on'));
        self::assertStringContainsString('approved by a second person', $text('approved', 'on'));
        self::assertStringContainsString('request to change the setting was withdrawn', $text('request_cancelled', ''));
        $this->expectException(\InvalidArgumentException::class);
        $text('set', 'sometimes');
    }

    /** THREAT-MODEL-SERVICE-STATUS.md SS-12 / SS-T10: fixed labels, numbers and times; anything else is refused. */
    public function testServiceDownAndRecoveredEmails(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');

        $down = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::SERVICE_DOWN, [
            'name' => 'Olu', 'service' => 'paystack', 'outcome' => 'server_error', 'code' => '503', 'failures' => '4', 'time' => '2026-12-12T10:00:00Z',
        ], 'k1');
        self::assertSame('Service down: Paystack', $down->subject);
        self::assertStringContainsString('the last 4 calls to it in a row failed', $down->textBody);
        self::assertStringContainsString('server error (HTTP 503) (12 Dec 2026, 11:00 WAT)', $down->textBody);
        self::assertStringContainsString('https://admin.paxofi.com/service-status', $down->textBody);

        $quiet = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::SERVICE_DOWN, [
            'name' => 'Olu', 'service' => 'go54', 'outcome' => 'no_response', 'code' => '0', 'failures' => '3', 'time' => '2026-12-12T10:00:00Z',
        ], 'k2');
        self::assertStringContainsString('no answer came back', $quiet->textBody);
        self::assertStringNotContainsString('HTTP', $quiet->textBody);

        $stale = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::SERVICE_DOWN, [
            'name' => 'Olu', 'service' => 'ns2', 'outcome' => 'old_data', 'code' => '0', 'failures' => '3', 'time' => '2026-12-12T10:00:00Z',
        ], 'k5');
        self::assertSame('Service down: DNS server ns2.paxofi.cloud', $stale->subject);
        self::assertStringContainsString('the last 3 checks in a row failed, and on the last one the server answered with old data', $stale->textBody);
        self::assertStringContainsString("Customers' domains keep working while at least one of our other DNS servers answers", $stale->textBody);

        $backup = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::SERVICE_DOWN, [
            'name' => 'Olu', 'service' => 'dns_backup', 'outcome' => 'old_data', 'code' => '0', 'failures' => '3', 'time' => '2026-12-12T10:00:00Z',
        ], 'k6');
        self::assertStringContainsString('Nightly DNS backup needs attention', $backup->textBody);
        self::assertStringContainsString('more than 26 hours old, or there was none', $backup->textBody);
        $backupOk = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::SERVICE_RECOVERED, [
            'name' => 'Olu', 'service' => 'dns_backup', 'since' => '2026-12-12T10:00:00Z', 'time' => '2026-12-12T10:45:00Z',
        ], 'k7');
        self::assertStringContainsString('Nightly DNS backup is up to date again', $backupOk->textBody);

        $up = $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::SERVICE_RECOVERED, [
            'name' => 'Olu', 'service' => 'brevo', 'since' => '2026-12-12T10:00:00Z', 'time' => '2026-12-12T10:45:00Z',
        ], 'k3');
        self::assertSame('Service back up: Brevo', $up->subject);
        self::assertStringContainsString('Brevo is answering again (12 Dec 2026, 11:45 WAT). We first saw it down at 12 Dec 2026, 11:00 WAT.', $up->textBody);

        $base = ['name' => 'Olu', 'service' => 'paystack', 'outcome' => 'server_error', 'code' => '503', 'failures' => '3', 'time' => '2026-12-12T10:00:00Z'];
        foreach ([['service' => 'hetzner'], ['outcome' => 'auth_refused'], ['code' => '99'], ['code' => '503<b>'], ['failures' => '0'], ['service' => 'https://evil.test']] as $i => $bad) {
            try {
                $templates->render(new EmailAddress('olu@example.ng'), EmailTemplates::SERVICE_DOWN, $bad + $base, 'k4' . $i);
                self::fail('rendered a service alert it should refuse');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        (new EmailTemplates('https://cloud.paxofi.com'))->render(new EmailAddress('olu@example.ng'), EmailTemplates::SERVICE_RECOVERED, ['name' => 'Olu', 'service' => 'brevo', 'since' => '', 'time' => ''], 'k5');
    }

    private const string REFERENCE = 'PXC-01JC0000000000000000000000';

    /** PY-12, PT-25: the credit email names the amount, the invoice and our reference, and links only to the portal. */
    public function testPaymentCreditedEmail(): void
    {
        $message = (new EmailTemplates('https://cloud.paxofi.com'))->render(new EmailAddress('ada@example.ng'), EmailTemplates::PAYMENT_CREDITED, [
            'name' => 'Ada', 'invoice' => 'PXC-2026-000042', 'reference' => self::REFERENCE, 'paid_minor' => '1234500', 'paid_currency' => 'NGN',
            'expected_minor' => '1234500', 'expected_currency' => 'NGN',
        ], 'k1');

        self::assertSame('Your payment was added to your account credit', $message->subject);
        self::assertStringContainsString('NGN 12,345.00', $message->textBody);
        self::assertStringContainsString('PXC-2026-000042', $message->htmlBody);
        self::assertStringContainsString(self::REFERENCE, $message->textBody);
        self::assertStringContainsString('https://cloud.paxofi.com/billing', $message->textBody);
        self::assertSame(EmailTemplates::PAYMENT_CREDITED, $message->tag);
    }

    /** Payments TF-8: a receipt, and it says it is not a tax invoice. */
    public function testCreditAddedIsAReceipt(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com');
        $parameters = [
            'name' => 'Ada', 'invoice' => 'PXT-2026-000007', 'reference' => self::REFERENCE, 'gateway' => 'paystack', 'credit_minor' => '1000000', 'fee_minor' => '25381',
            'paid_minor' => '1025381', 'paid_currency' => 'NGN',
        ];
        $message = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::CREDIT_ADDED, $parameters, 'k1');

        self::assertSame('Payment receipt: NGN 10,000.00 added to your credit', $message->subject);
        foreach (['Receipt: PXT-2026-000007', 'Payment processing fee: NGN 253.81', 'Paid with Paystack: NGN 10,253.81', 'not a tax invoice', 'https://cloud.paxofi.com/billing'] as $part) {
            self::assertStringContainsString($part, $message->textBody);
        }
        self::assertStringContainsString('NGN 10,253.81', $message->htmlBody);
        self::assertStringNotContainsString('processing fee', $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::CREDIT_ADDED, ['fee_minor' => '0', 'paid_minor' => '1000000'] + $parameters, 'k2')->textBody);
    }

    /** E-19, M-39. */
    public function testGoodNewsEmailsSayWhatHappenedAndLinkToOurPages(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com');
        $to = new EmailAddress('ada@example.ng');
        $receipt = [
            'name' => 'Ada', 'invoice' => 'PXC-2026-000042', 'reference' => self::REFERENCE, 'gateway' => 'paystack', 'invoice_minor' => '1000000', 'fee_minor' => '25381',
            'paid_minor' => '1025381', 'paid_currency' => 'NGN',
        ];
        $domain = ['name' => '<b>Ada</b>', 'domain' => 'shop.ng', 'expires_at' => '2027-12-27T23:30:00Z'];
        $hosting = ['name' => 'Ada', 'domain' => 'shop.ng', 'plan' => 'Cloud Start', 'paid_until' => '2027-12-27T10:00:00Z'];
        $expected = [
            [EmailTemplates::PAYMENT_RECEIVED, $receipt, 'Payment received for invoice PXC-2026-000042', ['Invoice total: NGN 10,000.00', 'Payment processing fee: NGN 253.81', 'Paid with Paystack: NGN 10,253.81', 'https://cloud.paxofi.com/billing']],
            [EmailTemplates::DOMAIN_REGISTERED, $domain, 'Your domain shop.ng is registered', ['Registered until: 28 Dec 2027', 'https://cloud.paxofi.com/my-domains']],
            [EmailTemplates::HOSTING_READY, $hosting, 'Your hosting for shop.ng is ready', ['Plan: Cloud Start', 'Paid until: 27 Dec 2027', 'we never email one', 'https://cloud.paxofi.com/my-hosting']],
        ];
        $missing = [];
        foreach ($expected as [$template, $parameters, $subject, $parts]) {
            $message = $templates->render($to, $template, $parameters, 'k-' . $template);
            self::assertSame($subject, $message->subject);
            self::assertStringNotContainsString('<b>Ada', $message->htmlBody);
            foreach ($parts as $part) {
                if (!str_contains($message->textBody, $part)) {
                    $missing[] = $part;
                }
            }
        }
        self::assertSame([], $missing);
        self::assertStringNotContainsString('processing fee', $templates->render($to, EmailTemplates::PAYMENT_RECEIVED, ['fee_minor' => '0', 'paid_minor' => '1000000'] + $receipt, 'k')->textBody);

        $refused = 0;
        foreach ([[EmailTemplates::PAYMENT_RECEIVED, ['invoice' => 'x'] + $receipt], [EmailTemplates::DOMAIN_REGISTERED, ['domain' => 'not a domain'] + $domain], [EmailTemplates::DOMAIN_REGISTERED, ['expires_at' => ''] + $domain], [EmailTemplates::HOSTING_READY, ['plan' => '<b>x</b>'] + $hosting]] as [$template, $parameters]) {
            try {
                $templates->render($to, $template, $parameters, 'k');
            } catch (\InvalidArgumentException) {
                $refused++;
            }
        }
        self::assertSame(4, $refused);
    }

    /** E-20, M-41: the logo is the only picture, the same for everyone; the contact details are in both versions. */
    public function testEveryEmailHasTheBrandLookAndTheContactDetails(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');
        $token = str_repeat('T', 43);
        $pictures = [];
        foreach ([[EmailTemplates::VERIFY_EMAIL, 'ada@example.ng'], [EmailTemplates::PASSWORD_RESET, 'bola@example.ng'], [EmailTemplates::STAFF_INVITATION, 'staff@paxofi.com']] as [$template, $to]) {
            $message = $templates->render(new EmailAddress($to), $template, ['name' => 'Ada', 'token' => $token], 'k');
            preg_match_all('/<img [^>]*src="([^"]*)"|url\(|<link|<script/i', $message->htmlBody, $found);
            $pictures[] = $found[1];
            $missing = array_filter(
                ['support@paxofi.com', 'billing@paxofi.com', 'hello-cloud@paxofi.com', '+234 916 243 2664', 'Paxofi Technologies LTD', '33, Oyebamiji Street, Oke Aro, Ogun State, Nigeria'],
                static fn (string $part): bool => !str_contains($message->htmlBody, $part) || !str_contains($message->textBody, $part),
            );
            self::assertSame([], $missing);
        }
        self::assertSame(array_fill(0, 3, ['https://cloud.paxofi.com/email/logo-mark.png']), $pictures);
        self::assertFileExists(dirname(__DIR__, 4) . '/frontend/public/email/logo-mark.png');
    }

    /** E-20: staging loads the logo from the live site; the links in the email stay on staging. */
    public function testTheLogoCanComeFromAnotherSiteWhileLinksStay(): void
    {
        $message = (new EmailTemplates('https://staging.example.test', logoSite: 'https://live.example.test/'))
            ->render(new EmailAddress('ada@example.ng'), EmailTemplates::VERIFY_EMAIL, ['name' => 'Ada', 'token' => self::TOKEN], 'k');

        self::assertSame(1, preg_match_all('/<img [^>]*src="([^"]*)"/', $message->htmlBody, $found));
        self::assertSame(['https://live.example.test/email/logo-mark.png'], $found[1]);
        self::assertSame(1, substr_count($message->htmlBody, 'https://live.example.test'));
        self::assertStringContainsString('href="https://staging.example.test/', $message->htmlBody);
        self::assertStringNotContainsString('live.example.test', $message->textBody);
    }

    public function testTheLogoSiteMustBeHttps(): void
    {
        $this->expectExceptionMessage('EMAIL_LOGO_SITE must be an https URL');
        new EmailTemplates('https://staging.example.test', logoSite: 'http://live.example.test');
    }

    /** Payments PT-90, PT-92: the staff and customer emails about a top-up name the top-up, not an invoice. */
    public function testTopUpProblemsAreNamedAsTopUps(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');
        $mismatch = [
            'name' => 'Ada', 'kind' => 'mismatch', 'gateway' => 'paystack', 'invoice' => 'PXT-2026-000007', 'reference' => self::REFERENCE, 'paid_minor' => '100', 'paid_currency' => 'NGN',
            'expected_minor' => '1000000', 'expected_currency' => 'NGN',
        ];
        $customer = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::PAYMENT_AMOUNT_MISMATCH, $mismatch, 'k1');
        self::assertStringContainsString('to top up your account (PXT-2026-000007)', $customer->textBody);
        $billing = $templates->render(new EmailAddress('billing@paxofi.com'), EmailTemplates::BILLING_PAYMENT_REVIEW, $mismatch, 'k2');
        self::assertStringContainsString('Top-up: PXT-2026-000007', $billing->textBody);
        self::assertStringNotContainsString('invoice is still unpaid', $billing->textBody);
        $limit = $templates->render(new EmailAddress('billing@paxofi.com'), EmailTemplates::BILLING_TOP_UP_LIMIT, ['name' => 'Bola', 'account' => str_repeat('a', 32)], 'k3');
        self::assertStringContainsString('Account: ' . str_repeat('a', 32), $limit->textBody);

        $this->expectException(\InvalidArgumentException::class);
        $templates->render(new EmailAddress('billing@paxofi.com'), EmailTemplates::BILLING_TOP_UP_LIMIT, ['name' => 'Bola', 'account' => '<b>x</b>'], 'k4');
    }

    /** Payments BT-7, BT-9, BT-10: Billing hears which transfer and why, never who sent it or how much. */
    public function testBankTransferAlertsNameOnlyTheTransferAndTheReason(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');
        $unplaced = $templates->render(new EmailAddress('billing@paxofi.com'), EmailTemplates::BILLING_TRANSFER_REVIEW, ['name' => 'Bola', 'kind' => 'unplaced', 'transfer' => str_repeat('c', 32), 'reference' => 'T123456789abc', 'reason' => 'unknown_customer'], 'k1');
        self::assertSame('A bank transfer could not be added to credit', $unplaced->subject);
        self::assertStringContainsString('Paystack reference: T123456789abc', $unplaced->textBody);
        self::assertStringContainsString('Reason: unknown_customer', $unplaced->textBody);
        $unresolved = $templates->render(new EmailAddress('billing@paxofi.com'), EmailTemplates::BILLING_TRANSFER_REVIEW, ['name' => 'Bola', 'kind' => 'unresolved', 'transfer' => str_repeat('c', 32), 'reference' => 'T1', 'reason' => 'unanswered'], 'k2');
        self::assertSame('A bank transfer was never confirmed', $unresolved->subject);
        $over = $templates->render(new EmailAddress('billing@paxofi.com'), EmailTemplates::BILLING_TRANSFER_REVIEW, ['name' => 'Bola', 'kind' => 'over_limit', 'account' => str_repeat('a', 32)], 'k3');
        self::assertStringContainsString('Account: ' . str_repeat('a', 32), $over->textBody);

        $this->expectException(\InvalidArgumentException::class);
        $templates->render(new EmailAddress('billing@paxofi.com'), EmailTemplates::BILLING_TRANSFER_REVIEW, ['name' => 'Bola', 'kind' => 'unplaced', 'transfer' => str_repeat('c', 32), 'reference' => '<b>x</b>', 'reason' => 'x'], 'k4');
    }

    /** Payments MC-10: the customer gets the number, amount and day; staff also get the account and who acted, never the sender or reference. */
    public function testManualCreditEmails(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');
        $base = ['name' => 'Ada Obi', 'number' => 'PXM-2027-000001', 'amount_minor' => '2500000', 'currency' => 'NGN', 'received_on' => '2026-12-30'];
        $added = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::MANUAL_CREDIT, $base + ['event' => 'added'], 'k1');
        self::assertSame('Payment receipt: NGN 25,000.00 added to your credit', $added->subject);
        self::assertStringContainsString('Receipt: PXM-2027-000001', $added->textBody);
        self::assertStringContainsString('Paid by bank transfer on: 30 December 2026', $added->textBody);
        $back = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::MANUAL_CREDIT, $base + ['event' => 'taken_back'], 'k2');
        self::assertSame('NGN 25,000.00 was taken back from your credit', $back->subject);

        $staff = $templates->render(new EmailAddress('billing@paxofi.com'), EmailTemplates::BILLING_MANUAL_CREDIT, [
            'name' => 'Bola', 'event' => 'requested', 'number' => 'PXM-2027-000001', 'account' => str_repeat('a', 32), 'amount_minor' => '2500000', 'currency' => 'NGN', 'actor_name' => 'Femi',
        ], 'k3');
        self::assertSame('Manual credit PXM-2027-000001 waits for approval', $staff->subject);
        self::assertStringContainsString('Staff member: Femi', $staff->textBody);
        self::assertStringContainsString('https://admin.paxofi.com/customer-credit', $staff->textBody);

        foreach ([['event' => 'sideways'], ['number' => 'PXT-2027-000001'], ['received_on' => '2026-02-30']] as $bad) {
            try {
                $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::MANUAL_CREDIT, $bad + $base + ['event' => 'added'], 'k4');
                self::fail('rendered ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
            }
        }
    }

    public function testOrderCancelledByStaffEmailCarriesOnlyTheNumbers(): void
    {
        $message = (new EmailTemplates('https://cloud.paxofi.com'))->render(new EmailAddress('ada@example.ng'), EmailTemplates::ORDER_CANCELLED_BY_STAFF, [
            'name' => 'Ada Obi', 'order' => 'PXO-2026-000009', 'invoice' => 'PXC-2026-000009',
        ], 'k1');

        self::assertSame('Your order PXO-2026-000009 was cancelled', $message->subject);
        self::assertStringContainsString('Hi Ada Obi,', $message->textBody);
        self::assertStringContainsString('PXC-2026-000009', $message->textBody);
        self::assertStringContainsString('nothing is owed', $message->htmlBody);
        self::assertStringNotContainsStringIgnoringCase('fraud', $message->textBody . $message->htmlBody, 'PT-76: no staff reason');
        self::assertSame(EmailTemplates::ORDER_CANCELLED_BY_STAFF, $message->tag);

        $this->expectException(\InvalidArgumentException::class);
        (new EmailTemplates('https://cloud.paxofi.com'))->render(new EmailAddress('ada@example.ng'), EmailTemplates::ORDER_CANCELLED_BY_STAFF, ['order' => '<b>', 'invoice' => 'PXC-2026-000009'], 'k2');
    }

    public function testPaymentMismatchEmailShowsBothAmounts(): void
    {
        $message = (new EmailTemplates('https://cloud.paxofi.com'))->render(new EmailAddress('ada@example.ng'), EmailTemplates::PAYMENT_AMOUNT_MISMATCH, [
            'name' => 'Ada', 'invoice' => 'PXC-2026-000042', 'reference' => self::REFERENCE, 'paid_minor' => '1000005', 'paid_currency' => 'USD',
            'expected_minor' => '1000000', 'expected_currency' => 'NGN',
        ], 'k2');

        self::assertSame('We need to check a payment', $message->subject);
        self::assertStringContainsString('USD 10,000.05', $message->textBody);
        self::assertStringContainsString('NGN 10,000.00', $message->textBody);
    }

    public function testBillingReviewEmailGoesToTheAdminConsole(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');

        $message = $templates->render(new EmailAddress('billing@paxofi.com'), EmailTemplates::BILLING_PAYMENT_REVIEW, [
            'name' => 'Bola', 'kind' => 'mismatch', 'gateway' => 'flutterwave', 'invoice' => 'PXC-2026-000042', 'reference' => self::REFERENCE,
            'paid_minor' => '5', 'paid_currency' => 'NGN', 'expected_minor' => '1234500', 'expected_currency' => 'NGN',
        ], 'k3');

        self::assertSame('Payment needs review: PXC-2026-000042', $message->subject);
        self::assertStringContainsString('A Flutterwave payment did not match', $message->textBody);
        self::assertStringContainsString('NGN 0.05', $message->textBody);
        self::assertStringContainsString('https://admin.paxofi.com/audit-log', $message->textBody);
        self::assertStringNotContainsString('href="https://cloud.paxofi.com', $message->htmlBody);
    }

    /** Payments PS-1, PS-2: we say that we do not know, never an amount received. */
    public function testUnansweredPaymentsAndRefundsSayWhatToDo(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');
        $to = new EmailAddress('billing@paxofi.com');
        $payment = [
            'name' => 'Bola', 'gateway' => 'paystack', 'invoice' => 'PXC-2026-000042', 'reference' => self::REFERENCE,
            'paid_minor' => '0', 'paid_currency' => 'NGN', 'expected_minor' => '1234500', 'expected_currency' => 'NGN',
        ];
        foreach (['unanswered' => 'stays open', 'unanswered_closed' => 'closed without an answer'] as $kind => $words) {
            $message = $templates->render($to, EmailTemplates::BILLING_PAYMENT_REVIEW, ['kind' => $kind] + $payment, 'k1');
            self::assertStringContainsString($words, $message->textBody);
            self::assertStringContainsString('Received: not known', $message->textBody);
            self::assertStringNotContainsString('NGN 0.00', $message->textBody . $message->htmlBody);
        }
        $refund = ['name' => 'Bola', 'invoice' => 'PXC-2026-000042', 'amount_minor' => '500000', 'currency' => 'NGN', 'destination' => 'gateway', 'reason' => 'customer_request'];
        $waiting = $templates->render($to, EmailTemplates::BILLING_REFUND, ['event' => 'payout_needs_decision', 'actor_name' => ''] + $refund, 'k2');
        self::assertSame('Refund payout needs decision: PXC-2026-000042', $waiting->subject);
        self::assertStringContainsString('two staff members must give the same answer', $waiting->textBody);
        self::assertStringContainsString('Staff member: Bola Ade.', $templates->render($to, EmailTemplates::BILLING_REFUND, ['event' => 'said_paid', 'actor_name' => 'Bola Ade'] + $refund, 'k3')->textBody);
    }

    /** PT-25: nothing that is not a strict invoice number, reference, amount, currency or fixed code is ever printed. */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformedPaymentParameters')]
    public function testMalformedPaymentParametersAreRefused(string $template, string $field, string $value): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');
        $parameters = [
            'name' => 'Ada', 'kind' => 'credited', 'gateway' => 'paystack', 'invoice' => 'PXC-2026-000042', 'reference' => self::REFERENCE,
            'paid_minor' => '100', 'paid_currency' => 'NGN', 'expected_minor' => '100', 'expected_currency' => 'NGN',
        ];
        $parameters[$field] = $value;

        $this->expectException(\InvalidArgumentException::class);
        $templates->render(new EmailAddress('ada@example.ng'), $template, $parameters, 'k9');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function malformedPaymentParameters(): iterable
    {
        yield 'invoice markup' => [EmailTemplates::PAYMENT_CREDITED, 'invoice', '<a href="https://evil.example">PXC</a>'];
        yield 'reference link' => [EmailTemplates::PAYMENT_CREDITED, 'reference', 'evil.example'];
        yield 'negative amount' => [EmailTemplates::PAYMENT_AMOUNT_MISMATCH, 'paid_minor', '-5'];
        yield 'decimal amount' => [EmailTemplates::PAYMENT_AMOUNT_MISMATCH, 'expected_minor', '12.50'];
        yield 'unknown currency' => [EmailTemplates::PAYMENT_CREDITED, 'paid_currency', 'GBP'];
        yield 'unknown kind' => [EmailTemplates::BILLING_PAYMENT_REVIEW, 'kind', 'refund'];
        yield 'unknown gateway' => [EmailTemplates::BILLING_PAYMENT_REVIEW, 'gateway', 'stripe'];
    }

    /** THREAT-MODEL-HOSTING.md HO-45, HO-49, H-32: our Billing link only, the dates and a changed price said in words. */
    public function testHostingRenewal(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud');
        $to = new EmailAddress('ada@example.ng');
        $params = [
            'name' => 'Ada Obi', 'domain' => 'example.com.ng', 'plan' => 'Cloud Start', 'invoice' => 'PXC-2027-000042', 'total_minor' => '2687500', 'price_minor' => '2500000',
            'last_price_minor' => '2000000', 'currency' => 'NGN', 'paid_until' => '2027-12-01T23:30:00Z',
        ];
        $subjects = [];
        foreach (array_keys(RenewalReminder::STAGES) as $stage) {
            $mail = $templates->render($to, EmailTemplates::HOSTING_RENEWAL, ['stage' => $stage] + $params, 'k-' . $stage);
            $subjects[$stage] = $mail->subject;
            self::assertSame(1, preg_match_all('/https?:\/\//', $mail->textBody), 'one link only');
            self::assertStringContainsString('https://cloud.paxofi.com/billing', $mail->textBody);
            self::assertStringContainsString('PXC-2027-000042 (NGN 26,875.00, tax included)', $mail->textBody);
            self::assertStringContainsString('NGN 25,000.00 before tax; the last one was NGN 20,000.00', $mail->textBody);
        }
        // 23:30 UTC is the next day in Lagos.
        self::assertSame([
            'last' => 'Last reminder: your hosting for example.com.ng ends on 1 Jan 2028',
            'late' => 'Your hosting for example.com.ng will be suspended on 5 Dec 2027',
            'due' => 'Your hosting for example.com.ng is due now',
            'd1' => 'Your hosting for example.com.ng needs to be paid by 2 Dec 2027',
            'd7' => 'Your hosting for example.com.ng is paid until 2 Dec 2027',
            'invoice' => 'Your hosting for example.com.ng renews on 2 Dec 2027',
        ], $subjects);
        $same = $templates->render($to, EmailTemplates::HOSTING_RENEWAL, ['stage' => 'd7', 'last_price_minor' => '2500000'] + $params, 'k1');
        self::assertStringNotContainsString('the last one was', $same->textBody);
        // HO-72, HO-46: extra days move the dates; an invoice paid from credit says when.
        $moved = $templates->render($to, EmailTemplates::HOSTING_RENEWAL, ['stage' => 'late', 'extra_days' => '7'] + $params, 'k2');
        self::assertSame('Your hosting for example.com.ng will be suspended on 12 Dec 2027', $moved->subject);
        $credit = $templates->render($to, EmailTemplates::HOSTING_RENEWAL, ['stage' => 'invoice', 'from_credit' => '1'] + $params, 'k3');
        self::assertStringContainsString('we pay it from there on 25 Nov 2027', $credit->textBody);

        // Every name staff may give a plan (HostingPlanDraft) can be sent.
        self::assertStringContainsString("Shop's 1.5, A/B (new) & +", $templates->render($to, EmailTemplates::HOSTING_RENEWAL, ['stage' => 'd7', 'plan' => "Shop's 1.5, A/B (new) & +"] + $params, 'k2')->textBody);
        foreach ([['stage' => 'd2'], ['domain' => 'evil.com/pay'], ['plan' => 'Visit https://evil.example'], ['plan' => ''], ['invoice' => 'pay-here'], ['currency' => 'EUR'], ['paid_until' => 'soon']] as $i => $bad) {
            try {
                $templates->render($to, EmailTemplates::HOSTING_RENEWAL, $bad + ['stage' => 'd7'] + $params, 'kb' . $i);
                self::fail('rendered a renewal email it should refuse: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
            }
        }
    }

    /** Hosting HO-50, HO-52, HO-55, HO-56: one link to our own site, and nothing unreadable is sent. */
    public function testHostingState(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud');
        $to = new EmailAddress('ada@example.ng');
        $params = ['name' => 'Ada Obi', 'domain' => 'example.com.ng', 'plan' => 'Cloud Start', 'invoice' => 'PXC-2027-000042', 'total_minor' => '2687500', 'currency' => 'NGN', 'paid_until' => '2027-12-01T23:30:00Z'];
        $subjects = [];
        foreach (['suspended' => '/billing', 'back' => '/my-hosting', 'ending' => '/my-hosting', 'ended' => '/my-hosting', 'ended_off' => '/my-hosting', 'stopped' => '/my-hosting', 'more_time' => '/billing'] as $stage => $path) {
            $mail = $templates->render($to, EmailTemplates::HOSTING_STATE, ['stage' => $stage, 'cause' => 'phishing', 'extra_days' => $stage === 'more_time' ? '7' : '0', 'runs' => '1'] + $params, 'k-' . $stage);
            $subjects[$stage] = $mail->subject;
            self::assertSame(1, preg_match_all('/https?:\/\//', $mail->textBody), 'one link only');
            self::assertStringContainsString('https://cloud.paxofi.com' . $path, $mail->textBody);
        }
        self::assertSame([
            'suspended' => 'Your hosting for example.com.ng is suspended',
            'back' => 'Your hosting for example.com.ng is back on',
            'ending' => 'Your hosting for example.com.ng ends on 2 Dec 2027',
            'ended' => 'Your hosting for example.com.ng has ended',
            'ended_off' => 'Your hosting for example.com.ng has ended',
            'stopped' => 'Your hosting for example.com.ng is suspended: contact support',
            'more_time' => 'More time to pay for your hosting for example.com.ng',
        ], $subjects);
        // HO-54: each fixed reason in its own words, and how to object.
        $texts = [];
        foreach (StopCause::cases() as $cause) {
            $texts[] = $templates->render($to, EmailTemplates::HOSTING_STATE, ['stage' => 'stopped', 'cause' => $cause->value] + $params, 'k')->textBody;
        }
        self::assertCount(8, array_unique($texts));
        self::assertStringContainsString('If you think this is a mistake, tell us why', $texts[0]);
        $more = $templates->render($to, EmailTemplates::HOSTING_STATE, ['stage' => 'more_time', 'extra_days' => '7', 'runs' => '1'] + $params, 'k')->textBody;
        self::assertStringContainsString('Pay it before 12 Dec 2027 to keep the hosting running', $more);
        $late = $templates->render($to, EmailTemplates::HOSTING_STATE, ['stage' => 'more_time', 'extra_days' => '14', 'runs' => '0'] + $params, 'k')->textBody;
        self::assertStringContainsString('You can pay the invoice until 15 Jan 2028', $late);
        $suspended = $templates->render($to, EmailTemplates::HOSTING_STATE, ['stage' => 'suspended'] + $params, 'k')->textBody;
        self::assertStringContainsString('PXC-2027-000042 (NGN 26,875.00, tax included)', $suspended);
        self::assertStringContainsString('before 1 Jan 2028, the hosting ends', $suspended);
        // HO-82, HO-85: until when the files are kept, and how to get the hosting back.
        $kept = ['kept_until' => '2027-12-31T12:00:00Z', 'comeback' => '1'];
        foreach (['ended', 'ended_off', 'deleting'] as $stage) {
            $text = $templates->render($to, EmailTemplates::HOSTING_STATE, ['stage' => $stage] + $kept + $params, 'k')->textBody;
            self::assertStringContainsString('31 Dec 2027', $text);
            self::assertStringContainsString('choose "Get this hosting back" on My hosting', $text);
            self::assertSame(1, preg_match_all('/https?:\/\//', $text));
            $stopped = $templates->render($to, EmailTemplates::HOSTING_STATE, ['stage' => $stage, 'comeback' => '0'] + $kept + $params, 'k')->textBody;
            self::assertStringNotContainsString('Get this hosting back', $stopped);
            self::assertStringContainsString('contact our support team before then', $stopped);
        }
        foreach (['0', '1'] as $here) {
            $deleted = $templates->render($to, EmailTemplates::HOSTING_STATE, ['stage' => 'deleted', 'points_here' => $here] + $params, 'k')->textBody;
            self::assertStringContainsString('have now deleted the files, mailboxes and databases', $deleted);
            self::assertSame($here === '1', str_contains($deleted, 'still point to our server'));
            self::assertStringNotContainsString('hosting back', $deleted);
        }
        self::assertSame('Last warning: the files of example.com.ng will be deleted', $templates->render($to, EmailTemplates::HOSTING_STATE, ['stage' => 'deleting'] + $kept + $params, 'k')->subject);
        foreach ([['stage' => 'removed'], ['stage' => 'deleting'], ['stage' => 'deleting', 'kept_until' => 'soon'], ['domain' => 'evil.com/pay'], ['plan' => 'Visit https://evil.example'], ['invoice' => 'pay-here'], ['paid_until' => 'soon'], ['extra_days' => '15'], ['stage' => 'stopped', 'cause' => 'Pay at evil.example']] as $i => $bad) {
            try {
                $templates->render($to, EmailTemplates::HOSTING_STATE, $bad + ['stage' => 'suspended'] + $params, 'kb' . $i);
                self::fail('rendered a hosting email it should refuse: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
            }
        }
    }

    /** Hosting HO-46: what came of paying from credit, with one link to our own page. */
    public function testHostingCreditRenewal(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud');
        $to = new EmailAddress('ada@example.ng');
        $params = ['name' => 'Ada Obi', 'domain' => 'example.com.ng', 'plan' => 'Cloud Start', 'invoice' => 'PXC-2027-000042', 'total_minor' => '2687500', 'currency' => 'NGN'];
        $subjects = [];
        foreach (['renewed' => '/my-hosting', 'insufficient_credit' => '/billing', 'consent_lapsed' => '/billing'] as $outcome => $path) {
            $mail = $templates->render($to, EmailTemplates::HOSTING_CREDIT_RENEWAL, ['outcome' => $outcome] + $params, 'k-' . $outcome);
            $subjects[] = $mail->subject;
            self::assertSame(1, preg_match_all('/https?:\/\//', $mail->textBody));
            self::assertStringContainsString('https://cloud.paxofi.com' . $path, $mail->textBody);
            self::assertStringContainsString('PXC-2027-000042 (NGN 26,875.00, tax included)', $mail->textBody);
        }
        self::assertSame([
            'We renewed your hosting for example.com.ng from your account credit',
            'Your account credit does not cover the hosting for example.com.ng',
            'Your hosting for example.com.ng was not renewed from account credit',
        ], $subjects);
        $this->expectException(\InvalidArgumentException::class);
        $templates->render($to, EmailTemplates::HOSTING_CREDIT_RENEWAL, ['outcome' => 'failed'] + $params, 'k');
    }

    /** Hosting HO-51, HO-64: staff get counts and codes, never a customer. */
    public function testHostingAlertsToStaff(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.example');
        $to = new EmailAddress('staff@example.ng');
        $held = $templates->render($to, EmailTemplates::HOSTING_SUSPENSIONS_HELD, ['name' => 'Bola', 'wanted' => '11', 'running' => '20', 'time' => '2027-12-04T12:00:00Z'], 'k');
        self::assertStringContainsString('11 of 20 running hosting services', $held->textBody);
        self::assertStringContainsString('https://admin.example/hosting-accounts', $held->textBody);
        $texts = [];
        foreach (['suspended_by_hand', 'account_differs', 'server_refused', 'server_unreachable'] as $code) {
            $texts[] = $templates->render($to, EmailTemplates::ORDER_NEEDS_STAFF, ['name' => 'Bola', 'alert' => 'hosting_state', 'order' => 'PXO-2027-000042', 'kind' => '', 'code' => $code, 'uncertain' => '0', 'time' => '2027-12-04T12:00:00Z'], 'k')->textBody;
        }
        self::assertCount(4, array_unique($texts));
        $this->expectException(\InvalidArgumentException::class);
        $templates->render($to, EmailTemplates::HOSTING_SUSPENSIONS_HELD, ['name' => 'Bola', 'wanted' => 'all', 'running' => '20', 'time' => '2027-12-04T12:00:00Z'], 'k');
    }

    /** Hosting HO-78. */
    public function testAHostingTokenThatRunsOut(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.example');
        $to = new EmailAddress('staff@example.ng');
        $texts = [];
        foreach (['30', '1', '0'] as $days) {
            $mail = $templates->render($to, EmailTemplates::HOSTING_TOKEN_EXPIRES, ['name' => 'Bola', 'server' => 'Web 1', 'expires_on' => '2027-06-30', 'days' => $days], 'k');
            self::assertStringContainsString('https://admin.example/api-providers/server-providers', $mail->textBody);
            $texts[] = $mail->textBody;
        }
        self::assertStringContainsString('runs out in 30 days, on 30 June 2027', $texts[0]);
        self::assertStringContainsString('runs out tomorrow', $texts[1]);
        self::assertStringContainsString('ran out on 30 June 2027', $texts[2]);
        self::assertStringContainsString('Nothing else stops.', $templates->render($to, EmailTemplates::HOSTING_TOKEN_EXPIRES, ['name' => 'Bola', 'server' => 'Web 1', 'expires_on' => '2027-06-30', 'days' => '3', 'use' => 'delete'], 'k')->textBody);
        $this->expectException(\InvalidArgumentException::class);
        $templates->render($to, EmailTemplates::HOSTING_TOKEN_EXPIRES, ['name' => 'Bola', 'server' => '<b>', 'expires_on' => '2027-06-30', 'days' => '3'], 'k');
    }

    /** Deploy pipeline SA-1: names the provider and the date, links to its page, never holds a key. */
    public function testAKeyThatShouldBeReplaced(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.example');
        $to = new EmailAddress('staff@example.ng');
        $render = static fn (string $provider, string $days): EmailMessage => $templates->render($to, EmailTemplates::CREDENTIAL_REVIEW_DUE, ['name' => 'Bola', 'provider' => $provider, 'review_on' => '2027-06-30', 'days' => $days], 'k');
        self::assertSame('Replace the Paystack key by 30 June 2027', $render('paystack', '30')->subject);
        self::assertStringContainsString('within 30 days, by 30 June 2027', $render('paystack', '30')->textBody);
        self::assertStringContainsString('https://admin.example/api-providers/payment-gateways', $render('paystack', '1')->textBody);
        self::assertStringContainsString('https://admin.example/api-providers/domain-registrars', $render('namecheap', '0')->textBody);
        self::assertStringContainsString('https://admin.example/api-providers/server-providers', $render('hetzner', '3')->textBody);
        self::assertSame('The DomainNameAPI key is past its review date', $render('domainnameapi', '-1')->subject);
        $this->expectException(\InvalidArgumentException::class);
        $render('nobody', '3');
    }

    /** Provisioning PV-223, PV-T115: fixed My domains link, no token or price, name and stage checked. */
    public function testDomainExpiryReminder(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud');
        $params = ['name' => 'Ada Obi', 'domain' => 'example.com.ng', 'stage' => 'd7', 'expires_at' => '2027-03-01T23:30:00Z', 'grace_days' => '30'];

        $week = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::DOMAIN_EXPIRY_REMINDER, $params, 'k1');
        // 23:30 UTC is the next day in Lagos.
        self::assertSame('example.com.ng expires on 2 Mar 2027', $week->subject);
        self::assertStringContainsString('Hi Ada Obi,', $week->textBody);
        self::assertStringContainsString('in about 7 days', $week->textBody);
        self::assertStringContainsString('https://cloud.paxofi.com/my-domains', $week->textBody);
        self::assertStringContainsString('href="https://cloud.paxofi.com/my-domains"', $week->htmlBody);
        self::assertSame(1, preg_match_all('/https?:\/\//', $week->textBody), 'one link only');
        self::assertStringNotContainsString('token', $week->textBody);
        self::assertSame(EmailTemplates::DOMAIN_EXPIRY_REMINDER, $week->tag);

        $tomorrow = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::DOMAIN_EXPIRY_REMINDER, ['stage' => 'd1'] + $params, 'k2');
        self::assertSame('example.com.ng expires tomorrow', $tomorrow->subject);

        $expired = $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::DOMAIN_EXPIRY_REMINDER, ['stage' => 'expired'] + $params, 'k3');
        self::assertSame('example.com.ng has expired', $expired->subject);
        self::assertStringContainsString('grace period of up to 30 days', $expired->textBody);

        foreach ([['domain' => 'evil.com/login'], ['domain' => '<b>x</b>.com'], ['stage' => 'd2'], ['expires_at' => '2027-03-01'], ['grace_days' => '-1']] as $i => $bad) {
            try {
                $templates->render(new EmailAddress('ada@example.ng'), EmailTemplates::DOMAIN_EXPIRY_REMINDER, $bad + $params, 'kb' . $i);
                self::fail('rendered a reminder it should refuse: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
            }
        }
    }

    /** THREAT-MODEL-PROVISIONING.md PV-241, PV-242, PV-238: one link, fixed wording, the order and amount only when renewed. */
    public function testDomainAutoRenewEmails(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud');
        $to = new EmailAddress('ada@example.ng');

        $renewed = $templates->render($to, EmailTemplates::DOMAIN_AUTO_RENEW, [
            'name' => 'Ada Obi', 'domain' => 'example.com.ng', 'outcome' => 'renewed', 'order' => 'PXO-2026-000042', 'amount_minor' => '1951125', 'currency' => 'NGN',
        ], 'k1');
        self::assertSame('We are renewing example.com.ng from your account credit', $renewed->subject);
        self::assertStringContainsString('Hi Ada Obi,', $renewed->textBody);
        self::assertStringContainsString('PXO-2026-000042', $renewed->textBody);
        self::assertStringContainsString('NGN 19,511.25', $renewed->textBody);
        self::assertStringContainsString('NGN 19,511.25', $renewed->htmlBody);
        self::assertSame(1, preg_match_all('/https?:\/\//', $renewed->textBody), 'one link only');
        self::assertStringContainsString('https://cloud.paxofi.com/my-domains', $renewed->textBody);
        self::assertSame(EmailTemplates::DOMAIN_AUTO_RENEW, $renewed->tag);

        $short = $templates->render($to, EmailTemplates::DOMAIN_AUTO_RENEW, ['name' => 'Ada Obi', 'domain' => 'example.com.ng', 'outcome' => 'insufficient_credit'], 'k2');
        self::assertSame('We could not auto-renew example.com.ng', $short->subject);
        self::assertStringContainsString('nothing was charged', $short->textBody);
        self::assertStringNotContainsString('PXO-', $short->textBody);

        $lapsed = $templates->render($to, EmailTemplates::DOMAIN_AUTO_RENEW, ['name' => 'Ada Obi', 'domain' => 'example.com.ng', 'outcome' => 'consent_lapsed'], 'k3');
        self::assertSame('Auto-renew for example.com.ng needs to be turned on again', $lapsed->subject);

        $base = ['name' => 'Ada Obi', 'domain' => 'example.com.ng', 'outcome' => 'renewed', 'order' => 'PXO-2026-000042', 'amount_minor' => '1951125', 'currency' => 'NGN'];
        foreach ([['domain' => 'evil.com/login'], ['outcome' => 'failed'], ['order' => 'https://evil.example'], ['amount_minor' => '-5'], ['currency' => 'EUR']] as $i => $bad) {
            try {
                $templates->render($to, EmailTemplates::DOMAIN_AUTO_RENEW, $bad + $base, 'kb' . $i);
                self::fail('rendered an auto-renew email it should refuse: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
            }
        }
    }

    /** THREAT-MODEL-PROVISIONING.md PV-278, PV-281: the code email names the domain and the code once; the notice carries no code. */
    public function testDomainTransferEmails(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud');
        $to = new EmailAddress('owner@example.ng');

        $code = $templates->render($to, EmailTemplates::DOMAIN_TRANSFER_CODE, ['name' => 'Ada Obi', 'domain' => 'example.com', 'code' => 'Ab1!x9yz<q>'], 'k1');
        self::assertSame('The transfer code for example.com', $code->subject);
        self::assertSame(1, substr_count($code->textBody, 'Ab1!x9yz<q>'));
        self::assertStringContainsString('Ab1!x9yz&lt;q&gt;', $code->htmlBody, 'escaped in HTML');
        self::assertSame(1, preg_match_all('/https?:\/\//', $code->textBody), 'one link only');
        self::assertSame(EmailTemplates::DOMAIN_TRANSFER_CODE, $code->tag);

        $started = $templates->render($to, EmailTemplates::DOMAIN_TRANSFER_OUT, ['name' => 'Ada Obi', 'domain' => 'example.com', 'outcome' => 'started'], 'k2');
        self::assertSame('example.com is being transferred to another registrar', $started->subject);
        $left = $templates->render($to, EmailTemplates::DOMAIN_TRANSFER_OUT, ['name' => 'Ada Obi', 'domain' => 'example.com', 'outcome' => 'left'], 'k3');
        self::assertSame('example.com has moved to another registrar', $left->subject);
        self::assertStringContainsString('move it to the new registrar\'s name servers within 30 days', $left->textBody, 'PV-351');

        foreach ([
            [EmailTemplates::DOMAIN_TRANSFER_CODE, ['name' => 'A', 'domain' => 'example.com', 'code' => 'has space']],
            [EmailTemplates::DOMAIN_TRANSFER_CODE, ['name' => 'A', 'domain' => 'evil.com/login', 'code' => 'Ab1!x9yz']],
            [EmailTemplates::DOMAIN_TRANSFER_OUT, ['name' => 'A', 'domain' => 'example.com', 'outcome' => 'cancelled']],
        ] as $i => [$template, $bad]) {
            try {
                $templates->render($to, $template, $bad, 'kb' . $i);
                self::fail('rendered a transfer email it should refuse: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
            }
        }
    }

    /** PV-339: a hold names the domain and the category in plain words, never a reason; lifting it says so. */
    public function testAbuseHoldEmailsNameTheCategoryOnly(): void
    {
        $templates = new EmailTemplates('https://app.paxoficloud.test');
        $to = new EmailAddress('owner@example.ng');

        $placed = $templates->render($to, EmailTemplates::DOMAIN_ABUSE_HOLD, ['name' => 'Ada Obi', 'domain' => 'example.com', 'category' => 'illegal_content', 'outcome' => 'placed'], 'k1');
        self::assertSame('example.com is suspended: contact support', $placed->subject);
        self::assertStringContainsString('being used for illegal content', $placed->textBody);
        self::assertStringContainsString('You can still renew it', $placed->textBody);
        self::assertStringContainsString('https://app.paxoficloud.test/my-domains', $placed->textBody);
        self::assertSame(EmailTemplates::DOMAIN_ABUSE_HOLD, $placed->tag);

        $lifted = $templates->render($to, EmailTemplates::DOMAIN_ABUSE_HOLD, ['name' => 'Ada Obi', 'domain' => 'example.com', 'category' => 'spam', 'outcome' => 'lifted'], 'k2');
        self::assertSame('example.com is no longer suspended', $lifted->subject);

        foreach ([
            ['name' => 'A', 'domain' => 'example.com', 'category' => 'rude', 'outcome' => 'placed'],
            ['name' => 'A', 'domain' => 'evil.com/login', 'category' => 'spam', 'outcome' => 'placed'],
            ['name' => 'A', 'domain' => 'example.com', 'category' => 'spam', 'outcome' => 'maybe'],
        ] as $i => $bad) {
            try {
                $templates->render($to, EmailTemplates::DOMAIN_ABUSE_HOLD, $bad, 'kb' . $i);
                self::fail('rendered an abuse hold email it should refuse: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
            }
        }
    }

    /** THREAT-MODEL-EXISTING-DOMAINS.md ED-8, ED-10. */
    public function testDomainsThatCameByAMatchOrACodeSayHowAndTheCodeEmailWarns(): void
    {
        $templates = new EmailTemplates('https://app.paxoficloud.test');
        $to = new EmailAddress('owner@example.ng');
        $linked = static fn (string $kind): string => $templates->render($to, EmailTemplates::DOMAIN_LINKED, ['name' => 'Ada Obi', 'domain' => 'example.com', 'to' => $kind], 'k')->textBody;
        self::assertStringContainsString('its owner email is the one you confirmed', $linked('matched'));
        self::assertStringContainsString('You entered the code', $linked('claimed'));
        self::assertStringContainsString('Someone entered the code we sent to this address', $linked('claimed_registrant'));
        $code = $templates->render($to, EmailTemplates::DOMAIN_CLAIM_CODE, ['name' => '', 'domain' => 'example.com', 'code' => '012345'], 'k');
        self::assertStringNotContainsString('012345', $code->subject);
        foreach (['012345', '15 minutes', 'our team never asks for it', 'ignore this email'] as $text) {
            self::assertStringContainsString($text, $code->textBody);
        }
        $this->expectException(\InvalidArgumentException::class);
        $templates->render($to, EmailTemplates::DOMAIN_CLAIM_CODE, ['name' => '', 'domain' => 'example.com', 'code' => '12345'], 'k');
    }

    /** Provisioning PV-388: names the domain, says what to do, and nothing about the account or the details. */
    public function testTheOwnerContactOfADomainIsToldOfAChange(): void
    {
        $templates = new EmailTemplates('https://app.paxoficloud.test');
        $to = new EmailAddress('contact@example.ng');
        foreach (['current' => 'is the owner contact of example.com', 'new' => 'was given as the new owner contact of example.com'] as $kind => $why) {
            $mail = $templates->render($to, EmailTemplates::DOMAIN_CONTACT_NOTICE, ['name' => '', 'domain' => 'example.com', 'to' => $kind], 'k');
            self::assertSame('A change of owner contact for example.com', $mail->subject);
            foreach ([$why, 'Hi there', 'If you did not, contact our support team'] as $text) {
                self::assertStringContainsString($text, $mail->textBody);
            }
        }
        foreach ([['to' => 'someone', 'domain' => 'example.com'], ['to' => 'new', 'domain' => 'evil.com/login']] as $bad) {
            try {
                $templates->render($to, EmailTemplates::DOMAIN_CONTACT_NOTICE, $bad, 'kb');
                self::fail('rendered a contact email it should refuse: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
            }
        }
    }

    /** THREAT-MODEL-EXISTING-DOMAINS.md ED-12, ED-18: both sides hear of a link, and the customer of its end. */
    public function testDomainLinkedTellsEachSideWhatChanged(): void
    {
        $templates = new EmailTemplates('https://app.paxoficloud.test');
        $to = new EmailAddress('owner@example.ng');
        $base = ['name' => 'Ada Obi', 'domain' => 'example.com', 'held_until' => '2027-01-05T09:00:00Z'];
        $account = $templates->render($to, EmailTemplates::DOMAIN_LINKED, ['to' => 'account'] + $base, 'k1');
        self::assertSame('example.com is now in your PaxofiCloud account', $account->subject);
        self::assertStringContainsString('renew it and pay for it there', $account->textBody);
        self::assertStringContainsString('5 Jan 2027', $account->textBody);
        $registrant = $templates->render($to, EmailTemplates::DOMAIN_LINKED, ['to' => 'registrant', 'name' => ''] + $base, 'k2');
        self::assertStringContainsString('Hi there', $registrant->textBody);
        self::assertStringContainsString('If this was not you', $registrant->textBody);
        $removed = $templates->render($to, EmailTemplates::DOMAIN_LINKED, ['name' => 'Ada Obi', 'domain' => 'example.com', 'to' => 'removed'], 'k3');
        self::assertSame('example.com was removed from your PaxofiCloud account', $removed->subject);
        foreach ([['to' => 'someone'] + $base, ['to' => 'account', 'domain' => 'evil.com/login'] + $base] as $i => $bad) {
            try {
                $templates->render($to, EmailTemplates::DOMAIN_LINKED, $bad, 'kb' . $i);
                self::fail('rendered a link email it should refuse: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
            }
        }
    }

    /** PV-330: names the registrar and the deadline, says there is no link of ours, and refuses anything unreadable. */
    public function testVerificationReminderNamesTheRegistrarAndTheDeadline(): void
    {
        $templates = new EmailTemplates('https://app.paxoficloud.test');
        $to = new EmailAddress('owner@example.ng');
        $base = ['name' => 'Ada Obi', 'domain' => 'example.com', 'registrar' => 'namecheap', 'stage' => 'd1', 'deadline' => '2027-01-05T09:00:00Z'];

        $first = $templates->render($to, EmailTemplates::DOMAIN_VERIFICATION_REMINDER, $base, 'k1');
        self::assertSame('Confirm your email address for example.com', $first->subject);
        self::assertStringContainsString('Look for an email from Namecheap', $first->textBody);
        self::assertStringContainsString('before 5 Jan 2027', $first->textBody);
        self::assertStringContainsString('this email has no confirmation link of its own', $first->textBody);
        self::assertSame(1, preg_match_all('/https?:\/\//', $first->textBody), 'one link only: My domains');
        self::assertSame(EmailTemplates::DOMAIN_VERIFICATION_REMINDER, $first->tag);

        $second = $templates->render($to, EmailTemplates::DOMAIN_VERIFICATION_REMINDER, ['stage' => 'd7'] + $base, 'k2');
        self::assertSame('Reminder: confirm your email address for example.com by 5 Jan 2027', $second->subject);

        foreach ([['registrar' => 'connectreseller'], ['stage' => 'd3'], ['deadline' => '2027-01-05'], ['domain' => 'evil.com/x']] as $i => $bad) {
            try {
                $templates->render($to, EmailTemplates::DOMAIN_VERIFICATION_REMINDER, $bad + $base, 'kb' . $i);
                self::fail('rendered a verification reminder it should refuse: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
            }
        }
    }

    /** Payments TF-10, TF-11: a refund of a top-up names the top-up, and staff hear of a hold without its note. */
    public function testTopUpRefundsAndCreditHolds(): void
    {
        $templates = new EmailTemplates('https://cloud.example.test', 'PaxofiCloud', 'https://admin.example.test');
        $to = new EmailAddress('ada@example.test');
        $money = ['name' => 'Ada', 'invoice' => 'PXT-2026-000001', 'amount_minor' => '1000000', 'currency' => 'NGN', 'destination' => 'gateway'];

        $refund = $templates->render($to, EmailTemplates::REFUND_APPROVED, $money + ['credit_note' => ''], 'k1');
        self::assertSame('Your refund for top-up PXT-2026-000001', $refund->subject);
        self::assertStringContainsString('paid back to the card or account you paid with', $refund->textBody);
        self::assertStringNotContainsString('invoice', $refund->textBody);
        $staff = $templates->render($to, EmailTemplates::BILLING_REFUND, $money + ['event' => 'approved', 'reason' => 'customer_request', 'actor_name' => 'Bola'], 'k2');
        self::assertStringContainsString('for top-up PXT-2026-000001 was approved', $staff->textBody);
        $outside = $templates->render($to, EmailTemplates::BILLING_EXTERNAL_REFUND, ['kind' => 'detected', 'gateway' => 'paystack', 'status' => 'completed', 'gateway_refund_id' => '3018284'] + $money, 'k3');
        self::assertStringContainsString('https://admin.example.test/customer-credit', $outside->textBody);
        self::assertStringContainsString('can no longer spend that part', $outside->textBody);

        $held = $templates->render($to, EmailTemplates::BILLING_CREDIT_HOLD, ['name' => 'Chika', 'event' => 'held', 'account' => str_repeat('a', 32), 'actor_name' => 'Bola'], 'k4');
        self::assertStringContainsString('put on hold', $held->subject);
        self::assertStringContainsString('Staff member: Bola', $held->textBody);
        $lifted = $templates->render($to, EmailTemplates::BILLING_CREDIT_HOLD, ['name' => 'Chika', 'event' => 'lifted', 'account' => str_repeat('a', 32)], 'k5');
        self::assertStringContainsString('lifted', $lifted->subject);
        $this->expectException(\InvalidArgumentException::class);
        $templates->render($to, EmailTemplates::BILLING_CREDIT_HOLD, ['name' => 'Chika', 'event' => 'held', 'account' => '<b>'], 'k6');
    }

    /** THREAT-MODEL-SUPPORT.md SU-6 (SU-T4): what happened and the reference, nothing that anyone wrote. */
    public function testSupportEmails(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', adminUrl: 'https://admin.example.test');
        $to = new EmailAddress('ada@example.test');
        $ticket = ['name' => 'Ada', 'reference' => 'S-ABCD2345', 'department' => 'technical', 'priority' => 'high', 'subject' => 'SECRET WORDS', 'message' => 'SECRET WORDS'];
        foreach ([
            [EmailTemplates::SUPPORT_TICKET, 'received', 'We received your support ticket S-ABCD2345', 'https://cloud.paxofi.com/support'],
            [EmailTemplates::SUPPORT_TICKET, 'answered', 'We answered your support ticket S-ABCD2345', 'https://cloud.paxofi.com/support'],
            [EmailTemplates::SUPPORT_TICKET, 'closed', 'We closed your support ticket S-ABCD2345', 'https://cloud.paxofi.com/support'],
            [EmailTemplates::SUPPORT_STAFF, 'opened', 'New support ticket S-ABCD2345', 'https://admin.example.test/support'],
            [EmailTemplates::SUPPORT_STAFF, 'replied', 'A customer wrote again in ticket S-ABCD2345', 'https://admin.example.test/support'],
            [EmailTemplates::SUPPORT_STAFF, 'overdue', 'Support ticket S-ABCD2345 is past its target', 'https://admin.example.test/support'],
        ] as [$template, $event, $subject, $link]) {
            $message = $templates->render($to, $template, ['event' => $event] + $ticket, 'k-' . $event);
            self::assertSame($subject, $message->subject);
            self::assertStringContainsString($link, $message->textBody);
            self::assertStringNotContainsString('SECRET', $message->textBody . $message->htmlBody);
        }
        self::assertStringContainsString("Department: Technical\nPriority: High", $message->textBody);
        $refused = 0;
        foreach ([[EmailTemplates::SUPPORT_TICKET, ['event' => 'x']], [EmailTemplates::SUPPORT_TICKET, ['event' => 'closed', 'reference' => '<b>']], [EmailTemplates::SUPPORT_STAFF, ['event' => 'opened', 'department' => 'x']], [EmailTemplates::SUPPORT_STAFF, ['event' => 'opened', 'priority' => 'x']]] as [$template, $wrong]) {
            try {
                $templates->render($to, $template, $wrong + $ticket, 'k');
            } catch (\InvalidArgumentException) {
                ++$refused;
            }
        }
        self::assertSame(4, $refused);
    }

    /** THREAT-MODEL-ABUSE-REPORTS.md AB-5, AB-10, AB-11 (AB-T2): nothing that anyone wrote, not even the name. */
    public function testAbuseReportEmails(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', adminUrl: 'https://admin.example.test');
        $to = new EmailAddress('ada@example.test');
        $said = ['name' => 'SECRET', 'address' => 'SECRET', 'details' => 'SECRET'];
        $receipt = $templates->render($to, EmailTemplates::ABUSE_RECEIPT, ['reference' => 'A-ABCD2345'] + $said, 'k1');
        self::assertSame('We received your abuse report A-ABCD2345', $receipt->subject);
        self::assertStringContainsString('Hi there', $receipt->textBody);
        $arrived = $templates->render($to, EmailTemplates::ABUSE_STAFF, ['name' => 'Bola', 'event' => 'arrived', 'reference' => 'A-ABCD2345', 'kind' => 'phishing'] + $said, 'k2');
        self::assertSame('New abuse report A-ABCD2345', $arrived->subject);
        self::assertStringContainsString("Report: A-ABCD2345\nKind: Fake website or phishing\n\nhttps://admin.example.test/abuse-reports", $arrived->textBody);
        foreach (['1' => 'An abuse report is past its target', '3' => '3 abuse reports are past their target'] as $number => $subject) {
            self::assertSame($subject, $templates->render($to, EmailTemplates::ABUSE_STAFF, ['name' => 'Bola', 'event' => 'missed', 'number' => (string) $number], 'k3')->subject);
        }
        self::assertStringNotContainsString('SECRET', $receipt->textBody . $receipt->htmlBody . $arrived->textBody . $arrived->htmlBody);
        $refused = 0;
        foreach ([[EmailTemplates::ABUSE_RECEIPT, ['reference' => '<b>']], [EmailTemplates::ABUSE_STAFF, ['event' => 'arrived', 'reference' => 'A-ABCD2345', 'kind' => 'x']], [EmailTemplates::ABUSE_STAFF, ['event' => 'missed', 'number' => '0']], [EmailTemplates::ABUSE_STAFF, ['event' => 'x', 'number' => '1']]] as [$template, $wrong]) {
            try {
                $templates->render($to, $template, $wrong, 'k');
            } catch (\InvalidArgumentException) {
                ++$refused;
            }
        }
        self::assertSame(4, $refused);
    }

    /** THREAT-MODEL-RECONCILIATION.md RC-11: how many and where, never what. */
    public function testTheReconciliationAlertSaysOnlyHowMany(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', adminUrl: 'https://admin.example.test');
        $to = new EmailAddress('bola@example.test');
        $message = $templates->render($to, EmailTemplates::RECONCILIATION_SERIOUS, ['name' => 'Bola', 'area' => 'payments', 'number' => '3', 'subject' => 'SECRET'], 'k');

        self::assertSame('Our payments records need a look', $message->subject);
        self::assertStringContainsString('found 3 new serious differences', $message->textBody);
        self::assertStringContainsString('https://admin.example.test/reconciliation', $message->textBody);
        self::assertStringNotContainsString('SECRET', $message->textBody . $message->htmlBody);
        self::assertStringContainsString('found 1 new serious difference between our hosting', $templates->render($to, EmailTemplates::RECONCILIATION_SERIOUS, ['name' => 'Bola', 'area' => 'hosting', 'number' => '1'], 'k')->textBody);
        foreach ([['area' => 'x', 'number' => '1'], ['area' => 'domains', 'number' => '0'], ['area' => 'domains', 'number' => '<b>']] as $wrong) {
            try {
                $templates->render($to, EmailTemplates::RECONCILIATION_SERIOUS, $wrong, 'k');
                self::fail('Rendered with wrong values.');
            } catch (\InvalidArgumentException) {
            }
        }
    }
}
