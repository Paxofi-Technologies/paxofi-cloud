<?php

declare(strict_types=1);

namespace PaxofiCloud\Cli;

use Paxofi\Core\Contracts\Command;
use PaxofiCloud\Application\Payments\CheckoutStarter;
use PaxofiCloud\Application\Payments\InvoiceExpiry;
use PaxofiCloud\Application\Payments\OrderCompensations;
use PaxofiCloud\Application\Payments\PaymentVerifier;
use PaxofiCloud\Application\Payments\RefundPayouts;
use PaxofiCloud\Application\Payments\Transfers\BankTransferWork;
use PaxofiCloud\Application\Reconciliation\PaymentReconciliation;
use PaxofiCloud\Infrastructure\Payments\WebhookSecretCopies;
use PaxofiCloud\Infrastructure\Secrets\CredentialIntakeWorker;

/**
 * `bin/paxoficloud payments:work [--once] [--max-seconds=N]` — the payments
 * worker (THREAT-MODEL-PAYMENTS.md PY-3). It is the only process with the
 * payments intake secret key and the payments key ring, so it is the only one
 * that can store or use a payment gateway key. It stores gateway keys
 * entered in the admin console, keeps the webhook secrets' own copies (WK-3), starts hosted checkouts for new payment
 * attempts (PY-6) and checks open attempts with the gateway on their
 * schedule, marking invoices paid when the gateway confirms (PY-8, PY-9,
 * PY-11), and once a minute expires unpaid new-order invoices past their
 * expiry that have no payment open (PY-16), and pays approved gateway
 * refunds out and follows them to their end (PY-27, PY-28). It looks for work
 * every second while idle, so a checkout page is usually ready within two
 * seconds of the customer's click. Runs for a bounded time and exits so the
 * container restarts it fresh. A failing checkout step never stops intake.
 */
final readonly class PaymentsWorkCommand implements Command
{
    /**
     * @param \Closure(): CredentialIntakeWorker $intake built lazily so keys are read only when it runs
     * @param (\Closure(int): void)|null $sleep
     * @param (\Closure(): CheckoutStarter)|null $checkouts built lazily, like the intake
     * @param (\Closure(): PaymentVerifier)|null $verifier built lazily, like the intake
     * @param (\Closure(): InvoiceExpiry)|null $expiry built lazily, like the intake
     * @param (\Closure(): RefundPayouts)|null $refunds built lazily, like the intake
     * @param (\Closure(): OrderCompensations)|null $compensations built lazily, like the intake (PV-34)
     * @param (\Closure(): WebhookSecretCopies)|null $webhookSecrets built lazily, like the intake (WK-3)
     * @param (\Closure(): PaymentReconciliation)|null $reconciliation the nightly comparison with the gateways, one page a loop (THREAT-MODEL-RECONCILIATION.md RC-2)
     * @param (\Closure(): BankTransferWork)|null $transfers bank transfer accounts and the transfers into them (THREAT-MODEL-PAYMENTS.md BT-4, BT-5)
     */
    public function __construct(
        private \Closure $intake,
        private Console $console,
        private ?\Closure $sleep = null,
        private ?\Closure $checkouts = null,
        private ?\Closure $verifier = null,
        private ?\Closure $expiry = null,
        private ?\Closure $refunds = null,
        private ?\Closure $compensations = null,
        private ?\Closure $webhookSecrets = null,
        private ?\Closure $reconciliation = null,
        private ?\Closure $transfers = null,
    ) {
    }

    public const int EXPIRY_EVERY_SECONDS = 60;
    public const int COPIES_EVERY_SECONDS = 60;

    public function name(): string
    {
        return 'payments:work';
    }

    public function execute(array $arguments): int
    {
        $once = in_array('--once', $arguments, true);
        $maxSeconds = 3600;
        foreach ($arguments as $argument) {
            if (preg_match('/^--max-seconds=(\d{1,6})$/', (string) $argument, $m) === 1) {
                $maxSeconds = max(1, (int) $m[1]);
            }
        }

        try {
            $intake = ($this->intake)();
            $checkouts = $this->checkouts !== null ? ($this->checkouts)() : null;
            $verifier = $this->verifier !== null ? ($this->verifier)() : null;
            $expiry = $this->expiry !== null ? ($this->expiry)() : null;
            $refunds = $this->refunds !== null ? ($this->refunds)() : null;
            $compensations = $this->compensations !== null ? ($this->compensations)() : null;
            $webhookSecrets = $this->webhookSecrets !== null ? ($this->webhookSecrets)() : null;
            $reconciliation = $this->reconciliation !== null && !$once ? ($this->reconciliation)() : null;
            $transfers = $this->transfers !== null ? ($this->transfers)() : null;
        } catch (\InvalidArgumentException $e) {
            $this->console->error('Payments worker is not configured: ' . $e->getMessage());

            return 1;
        }

        $sleep = $this->sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
        $deadline = time() + $maxSeconds;
        $nextExpiry = 0;
        $nextCopies = 0;
        do {
            $handled = $intake->runOnce();
            // WK-4: at once after a new entry, else at start and once a minute.
            if ($webhookSecrets !== null && ($handled > 0 || time() >= $nextCopies)) {
                $nextCopies = time() + self::COPIES_EVERY_SECONDS;
                try {
                    $webhookSecrets->runOnce();
                } catch (\Throwable $e) {
                    $this->console->error('Webhook secret step failed: ' . $e::class);
                }
            }
            $started = 0;
            $checked = 0;
            try {
                $started = $checkouts?->runOnce() ?? 0;
            } catch (\Throwable $e) {
                // A database hiccup must not stop credential intake; the next loop tries again.
                $this->console->error('Checkout step failed: ' . $e::class);
            }
            try {
                $checked = $verifier?->runOnce() ?? 0;
            } catch (\Throwable $e) {
                $this->console->error('Verify step failed: ' . $e::class);
            }
            $refunded = 0;
            try {
                $refunded = $refunds?->runOnce() ?? 0;
            } catch (\Throwable $e) {
                $this->console->error('Refund step failed: ' . $e::class);
            }
            $compensated = 0;
            try {
                $compensated = $compensations?->runOnce() ?? 0;
            } catch (\Throwable $e) {
                $this->console->error('Compensation step failed: ' . $e::class);
            }
            $transferred = 0;
            try {
                $transferred = $transfers?->runOnce() ?? 0;
            } catch (\Throwable $e) {
                $this->console->error('Bank transfer step failed: ' . $e::class);
            }
            $expired = 0;
            if ($expiry !== null && ($once || time() >= $nextExpiry)) {
                $nextExpiry = time() + self::EXPIRY_EVERY_SECONDS;
                try {
                    $expired = $expiry->runOnce();
                } catch (\Throwable $e) {
                    $this->console->error('Expiry step failed: ' . $e::class);
                }
            }
            $compared = 0;
            try {
                // Last, and one page at a time: checkouts and refunds come first (RC-T7).
                $compared = $reconciliation?->runOnce() ?? 0;
            } catch (\Throwable $e) {
                // Not checked: it is tried again, and the page says when it last worked (RC-8).
                $this->console->error('Reconciliation step failed: ' . $e::class);
            }
            if ($once) {
                $this->console->line(sprintf('Handled %d gateway credential submission(s), %d payment start(s), %d payment check(s), %d refund payout step(s), %d compensated order(s), %d bank transfer step(s) and %d expired order(s).', $handled, $started, $checked, $refunded, $compensated, $transferred, $expired));

                return 0;
            }
            if ($handled === 0 && $started === 0 && $checked === 0 && $refunded === 0 && $compensated === 0 && $transferred === 0 && $expired === 0 && $compared === 0) {
                $sleep(1);
            }
        } while (time() < $deadline);

        return 0;
    }
}
