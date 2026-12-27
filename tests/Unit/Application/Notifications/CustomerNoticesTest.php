<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Notifications;

use PaxofiCloud\Application\Contracts\CustomerNoticeStore;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Notifications\CustomerNotices;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-NOTIFICATIONS.md NB-1 to NB-4; N-2, N-7. */
final class CustomerNoticesTest extends TestCase
{
    private RecordingOutbox $outbox;
    private RecordingLogger $logger;
    /** @var \ArrayObject<int, array{string, string, string}> */
    private \ArrayObject $added;
    private CustomerNotices $notices;

    protected function setUp(): void
    {
        $this->outbox = new RecordingOutbox();
        $this->logger = new RecordingLogger();
        $this->added = new \ArrayObject();
        $store = new class ($this->added) implements CustomerNoticeStore {
            /** @param \ArrayObject<int, array{string, string, string}> $added */
            public function __construct(private \ArrayObject $added)
            {
            }

            public function add(string $emailLookup, string $area, string $title, \DateTimeImmutable $now): void
            {
                $this->added->append([$emailLookup, $area, $title]);
            }

            public function recent(string $identityId, \DateTimeImmutable $since, int $limit): array
            {
                return [];
            }

            public function unread(string $identityId, \DateTimeImmutable $since): int
            {
                return 0;
            }

            public function read(string $identityId, string $id, bool $older, \DateTimeImmutable $now): bool
            {
                return false;
            }
        };
        $this->notices = new CustomerNotices($this->outbox, $store, new EmailTemplates('https://notice.invalid'), new FixedClock(new \DateTimeImmutable('2027-01-02 09:00:00 UTC')), $this->logger);
    }

    public function testAnEmailOfTheListIsQueuedAndMakesOneNoticeWithItsSubject(): void
    {
        $to = new EmailAddress('Ada@example.ng');
        $this->notices->enqueue($to, EmailTemplates::DOMAIN_ABUSE_HOLD, ['name' => 'Ada', 'domain' => 'shop.ng', 'outcome' => 'lifted', 'category' => 'phishing']);
        $this->notices->enqueue($to, EmailTemplates::SECURITY_CHANGE, ['name' => 'Ada', 'change' => 'mfa_disabled', 'device' => 'Chrome on Windows', 'location' => 'Lagos', 'ip' => '198.51.100.7', 'time' => '2027-01-02T09:00:00Z']);

        self::assertCount(2, $this->outbox->queued);
        self::assertSame([
            [$to->hash(), 'domains', 'shop.ng is no longer suspended'],
            [$to->hash(), 'security', 'Security settings changed on your PaxofiCloud account'],
        ], $this->added->getArrayCopy());
        self::assertSame([], $this->logger->records);
    }

    /** NB-R1: the good news of E-19 is on the bell too. */
    public function testGoodNewsMakesNotices(): void
    {
        $to = new EmailAddress('ada@example.ng');
        $this->notices->enqueue($to, EmailTemplates::DOMAIN_REGISTERED, ['name' => 'Ada', 'domain' => 'shop.ng', 'expires_at' => '2027-12-27T10:00:00Z']);
        $this->notices->enqueue($to, EmailTemplates::HOSTING_READY, ['name' => 'Ada', 'domain' => 'shop.ng', 'plan' => 'Cloud Start', 'paid_until' => '2027-12-27T10:00:00Z']);
        self::assertSame([[$to->hash(), 'domains', 'Your domain shop.ng is registered'], [$to->hash(), 'hosting', 'Your hosting for shop.ng is ready']], $this->added->getArrayCopy());
        self::assertSame('billing', CustomerNotices::AREAS[EmailTemplates::PAYMENT_RECEIVED]);
    }

    /** NB-2: nothing that carries a way in, no staff email, and not the everyday sign-in email. */
    public function testNoOtherEmailMakesANotice(): void
    {
        $listed = array_keys(CustomerNotices::AREAS);
        self::assertSame([], array_diff($listed, EmailTemplates::names()));
        self::assertSame([], array_filter($listed, static fn (string $t): bool => str_starts_with($t, 'staff-') || str_starts_with($t, 'billing-')));
        foreach (array_diff(EmailTemplates::names(), $listed) as $template) {
            $this->notices->enqueue(new EmailAddress('ada@example.ng'), $template, ['name' => 'Ada', 'token' => str_repeat('a', 43), 'code' => '123456']);
        }
        self::assertCount(count(EmailTemplates::names()) - count($listed), $this->outbox->queued);
        self::assertSame([], $this->added->getArrayCopy());
        foreach ([EmailTemplates::VERIFY_EMAIL, EmailTemplates::PASSWORD_RESET, EmailTemplates::EMAIL_CHANGE_CONFIRM, EmailTemplates::EMAIL_CHANGED, EmailTemplates::DOMAIN_CLAIM_CODE, EmailTemplates::SIGN_IN_ALERT, EmailTemplates::ACCOUNT_EXISTS] as $never) {
            self::assertNotContains($never, $listed);
        }
    }

    /** N-2: the two listed emails that carry a token or a code leave it in the email. */
    public function testATokenOrCodeIsNeverInATitle(): void
    {
        $token = str_repeat('Tk', 22);
        $to = new EmailAddress('ada@example.ng');
        $this->notices->enqueue($to, EmailTemplates::MFA_RESET_SCHEDULED, ['name' => 'Ada', 'token' => $token, 'effective_at' => '2027-01-05T09:00:00Z']);
        $this->notices->enqueue($to, EmailTemplates::DOMAIN_TRANSFER_CODE, ['name' => 'Ada', 'domain' => 'shop.ng', 'code' => 'Secret-Code-1!', 'valid_until' => '']);
        self::assertSame(['Two-step verification will be turned off on your PaxofiCloud account', 'The transfer code for shop.ng'], array_column($this->added->getArrayCopy(), 2));
    }

    /** NB-4: the copy for the domain's contact address is not that person's notice. */
    public function testTheContactCopyOfALinkedDomainMakesNone(): void
    {
        foreach (['registrant', 'claimed_registrant', 'matched'] as $to) {
            $this->notices->enqueue(new EmailAddress('ada@example.ng'), EmailTemplates::DOMAIN_LINKED, ['name' => 'Ada', 'domain' => 'shop.ng', 'to' => $to, 'held_until' => '2027-01-05T09:00:00Z']);
        }
        self::assertSame(['shop.ng is now in your PaxofiCloud account'], array_column($this->added->getArrayCopy(), 2));
        self::assertCount(3, $this->outbox->queued);
    }

    /** NB-3, N-7: a title that cannot be made leaves the email alone. */
    public function testAnUnreadableTitleIsLoggedAndTheEmailStillQueued(): void
    {
        $this->notices->enqueue(new EmailAddress('ada@example.ng'), EmailTemplates::DOMAIN_TRANSFER_CODE, ['domain' => 'not a domain']);
        self::assertCount(1, $this->outbox->queued);
        self::assertSame([], $this->added->getArrayCopy());
        self::assertSame(['notice.title_failed'], array_column($this->logger->records, 'message'));
    }
}
