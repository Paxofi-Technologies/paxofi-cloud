<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Identity\EmailChange;

use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailChangeRecord;
use PaxofiCloud\Application\Contracts\EmailChangeStore;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Identity\Registration\RegisterCustomer;

/**
 * The new address confirms the change from its inbox (SRS IAM-015; threat
 * model §6.34, T-72, T-73, T-75).
 *
 * In one transaction the link is used, the address is re-checked, the
 * identity moves to the new address, the change is recorded with a 48-hour
 * undo link, and the undo email is queued to the old address. Sessions are
 * kept: whoever asked passed a step-up.
 */
final readonly class ConfirmEmailChange
{
    public const int PER_IP_LIMIT = 20;
    public const int WINDOW_SECONDS = 3600;
    /** T-70: the old address can undo the change for 48 hours. */
    public const int UNDO_TTL_SECONDS = 172_800;

    public function __construct(
        private EmailChangeStore $store,
        private EmailOutbox $outbox,
        private TransactionManager $transactions,
        private RateLimiter $limiter,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @param array<array-key, mixed> $data the decoded request body: exactly `token`
     * @throws EmailChangeRefused
     */
    public function confirm(#[\SensitiveParameter] array $data, ClientContext $client): void
    {
        $token = EmailChangeToken::from($data);
        $retry = $this->limiter->hit('email-change:confirm:ip:' . hash('sha256', $client->ip), self::PER_IP_LIMIT, self::WINDOW_SECONDS);
        if ($retry > 0) {
            throw EmailChangeRefused::throttled($retry);
        }

        try {
            $identityId = $this->transactions->transaction(function () use ($token, $client): string {
                $now = $this->clock->now();
                $request = $this->store->consumeRequest(hash('sha256', $token), $now);
                if ($request === null) {
                    throw new EmailChangeRefused(EmailChangeRefused::LINK_INVALID);
                }
                $identity = $this->store->identityForUpdate($request['identity_id']);
                if ($identity === null || $identity['status'] !== 'active') {
                    throw new EmailChangeRefused(EmailChangeRefused::LINK_INVALID);
                }
                // T-72, T-75: taken or reserved since the link was sent.
                if ($this->store->addressUnavailable($request['new_email_lookup'], $now)) {
                    throw new EmailChangeRefused(EmailChangeRefused::UNAVAILABLE);
                }
                $old = new EmailAddress($identity['email']);
                $undo = RegisterCustomer::newToken();
                $this->store->applyChange(new EmailChangeRecord(
                    bin2hex(random_bytes(16)),
                    $request['identity_id'],
                    $old->value,
                    $old->hash(),
                    $request['new_email'],
                    $request['new_email_lookup'],
                    hash('sha256', $undo),
                    $now,
                    $now->modify('+' . self::UNDO_TTL_SECONDS . ' seconds'),
                ));
                $this->outbox->enqueue($old, EmailTemplates::EMAIL_CHANGED, [
                    'name' => $identity['full_name'],
                    'token' => $undo,
                    'new_email' => self::masked($request['new_email']),
                    'device' => $client->device()->label(),
                    'location' => $client->location(),
                    'ip' => $client->ip,
                    'time' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                ]);

                return $request['identity_id'];
            });
        } catch (\PDOException $e) {
            // T-75: the unique index on email_lookup is the last guard; the whole change rolled back.
            if ((string) $e->getCode() === '23000') {
                throw new EmailChangeRefused(EmailChangeRefused::UNAVAILABLE);
            }
            throw $e;
        }

        $this->audit->record(AuditEventType::EMAIL_CHANGED, AuditEvent::SUCCESS, $client, $identityId);
    }

    /**
     * "ada@example.ng" -> "a***@e***.ng": enough for the owner to recognise,
     * not to copy, and no domain a mail client could turn into a link (T-53).
     */
    public static function masked(string $email): string
    {
        $at = strrpos($email, '@');
        $dot = strrpos($email, '.');
        if ($at === false || $at === 0 || $dot === false || $dot < $at + 2) {
            return '***';
        }
        $first = static fn (string $c): string => ctype_alnum($c) ? strtolower($c) : '*';

        return $first($email[0]) . '***@' . $first($email[$at + 1]) . '***' . strtolower(substr($email, $dot));
    }
}
