<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Notifications;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\CustomerNoticeStore;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;

/**
 * Queues the email as before and, for the emails listed here, writes the
 * notice for the customer's bell beside it (THREAT-MODEL-NOTIFICATIONS.md
 * NB-1 to NB-4). The title is the email's subject; nothing else is kept.
 */
final readonly class CustomerNotices implements EmailOutbox
{
    /** NB-2: the only emails that make a notice, with the part of the portal each belongs to. */
    public const array AREAS = [
        EmailTemplates::PAYMENT_CREDITED => 'billing',
        EmailTemplates::PAYMENT_AMOUNT_MISMATCH => 'billing',
        EmailTemplates::CREDIT_ADDED => 'billing',
        EmailTemplates::REFUND_APPROVED => 'billing',
        EmailTemplates::ORDER_CANCELLED_BY_STAFF => 'billing',
        EmailTemplates::HOSTING_RENEWAL => 'billing',
        EmailTemplates::HOSTING_CREDIT_RENEWAL => 'billing',
        EmailTemplates::HOSTING_STATE => 'hosting',
        EmailTemplates::DOMAIN_EXPIRY_REMINDER => 'domains',
        EmailTemplates::DOMAIN_AUTO_RENEW => 'domains',
        EmailTemplates::DOMAIN_TRANSFER_CODE => 'domains',
        EmailTemplates::DOMAIN_TRANSFER_OUT => 'domains',
        EmailTemplates::DOMAIN_VERIFICATION_REMINDER => 'domains',
        EmailTemplates::DOMAIN_ABUSE_HOLD => 'domains',
        EmailTemplates::DOMAIN_LINKED => 'domains',
        EmailTemplates::NEW_DEVICE_ALERT => 'security',
        EmailTemplates::SIGN_IN_ATTEMPTS_ALERT => 'security',
        EmailTemplates::SECURITY_CHANGE => 'security',
        EmailTemplates::MFA_RESET_SCHEDULED => 'security',
    ];

    /** NB-4: copies of the link email for a domain's contact address, who may not own it here. */
    private const array CONTACT_COPIES = ['registrant', 'claimed_registrant'];

    public function __construct(
        private EmailOutbox $outbox,
        private CustomerNoticeStore $store,
        private EmailTemplates $templates,
        private Clock $clock,
        private Logger $logger,
    ) {
    }

    public function enqueue(EmailAddress $to, string $template, array $parameters): string
    {
        $id = $this->outbox->enqueue($to, $template, $parameters);
        $area = self::AREAS[$template] ?? null;
        if ($area === null || ($template === EmailTemplates::DOMAIN_LINKED && in_array($parameters['to'] ?? '', self::CONTACT_COPIES, true))) {
            return $id;
        }
        $title = $this->title($to, $template, $parameters, $id);
        if ($title !== null) {
            $this->store->add($to->hash(), $area, $title, $this->clock->now());
        }

        return $id;
    }

    /** @param array<string, string> $parameters */
    private function title(EmailAddress $to, string $template, array $parameters, string $id): ?string
    {
        try {
            $title = mb_substr($this->templates->render($to, $template, $parameters, $id)->subject, 0, 255);
        } catch (\Throwable $e) {
            // NB-3: no database call was made here, so the email and its transaction are untouched.
            $this->logger->error('notice.title_failed', ['template' => $template, 'error' => $e::class]);

            return null;
        }

        return $title === '' ? null : $title;
    }
}
