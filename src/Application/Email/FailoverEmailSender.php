<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Email;

use PaxofiCloud\Application\Contracts\TransactionalEmailSender;

/**
 * Primary first; the secondary is used only when the primary fails
 * transiently (timeout, 5xx, 429). A rejection or a configuration error is
 * returned as-is: retrying a bad request elsewhere hides a bug, and an auth
 * error must be fixed, not routed around (threat model E-1).
 *
 * When the secondary fails too, the error names both reasons (the primary's
 * is the one an operator usually needs) and stays transient, so the worker
 * retries the primary later instead of dead-lettering on a secondary that
 * cannot deliver at all (for example a provider account still under review).
 * Every failure is also handed to the optional observer, so a quota refusal
 * is seen even when the failover delivers the message (E-17 c).
 */
final readonly class FailoverEmailSender implements TransactionalEmailSender
{
    /** @param (\Closure(EmailDeliveryFailed): void)|null $onFailure told of every primary and failover failure (E-17 c); must not throw */
    public function __construct(
        private TransactionalEmailSender $primary,
        private ?TransactionalEmailSender $secondary,
        private ?\Closure $onFailure = null,
    ) {
    }

    public function name(): string
    {
        return $this->primary->name() . ($this->secondary === null ? '' : '+' . $this->secondary->name());
    }

    public function send(EmailMessage $message): EmailReceipt
    {
        try {
            return $this->primary->send($message);
        } catch (EmailDeliveryFailed $failure) {
            $this->report($failure);
            if ($this->secondary === null || $failure->kind !== DeliveryFailureKind::Transient) {
                throw $failure;
            }
        }

        try {
            return $this->secondary->send($message);
        } catch (EmailDeliveryFailed $secondaryFailure) {
            $this->report($secondaryFailure);
            throw new EmailDeliveryFailed(
                DeliveryFailureKind::Transient,
                $this->name(),
                sprintf('%s: %s Failover %s: %s', $this->primary->name(), $failure->getMessage(), $this->secondary->name(), $secondaryFailure->getMessage()),
                $secondaryFailure,
            );
        }
    }

    private function report(EmailDeliveryFailed $failure): void
    {
        if ($this->onFailure === null) {
            return;
        }
        try {
            ($this->onFailure)($failure);
        } catch (\Throwable) {
            // An alert problem never changes how mail is sent (E-17).
        }
    }
}
