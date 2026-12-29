<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Payments;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Domain\Payments\GatewayMode;
use PaxofiCloud\Domain\Providers\ProviderConnection;
use PaxofiCloud\Infrastructure\Secrets\CredentialIntakeWorker;
use PaxofiCloud\Infrastructure\Secrets\ProviderCredentialWriter;
use PaxofiCloud\Infrastructure\Secrets\StoredCredential;
use PaxofiCloud\Integration\Payments\GatewayCredential;
use PaxofiCloud\Integration\Provider\ProviderCredentialSource;

/**
 * Keeps the webhook secret of each gateway in its own table, under its own
 * key ring (WK-3, WK-4). Runs only in the payments worker, the one process
 * with both rings. A copy that is missing, different or not readable is
 * written again, so a crash, a new ring or an older backup repairs itself.
 */
final readonly class WebhookSecretCopies
{
    /** @param 'dev'|'staging'|'prod' $environment */
    public function __construct(
        private string $environment,
        private GatewayMode $mode,
        private ProviderCredentialSource $entries,
        private ProviderCredentialSource&ProviderCredentialWriter $copies,
        private Clock $clock,
        private Logger $logger,
    ) {
    }

    /** @return int copies written */
    public function runOnce(): int
    {
        $written = 0;
        foreach (ProviderConnection::cases() as $provider) {
            $gateway = $provider->gateway();
            if ($gateway === null) {
                continue;
            }
            $id = $provider->credentialId($this->environment);
            try {
                $secret = GatewayCredential::from($gateway, $this->entries->load($id), $this->mode)->webhookSecret();
            } catch (\OutOfBoundsException) {
                continue; // Not connected yet.
            } catch (GatewayUnavailable|\RuntimeException|\InvalidArgumentException $e) {
                $this->logger->error('payments.webhook_secret_unreadable', ['credential_id' => $id, 'reason' => $e instanceof GatewayUnavailable ? $e->reason : 'not_readable']);
                continue;
            }
            // WK-8: the old Paystack test key has no separate webhook secret.
            if ($secret === null || $this->isCurrent($id, $secret)) {
                continue;
            }
            $this->copies->save(
                new StoredCredential($id, $provider->value, $this->environment, $provider->accessLevel()),
                $secret,
                $this->clock->now()->modify('+' . CredentialIntakeWorker::REVIEW_DAYS . ' days'),
            );
            $this->logger->info('payments.webhook_secret_copied', ['credential_id' => $id]);
            $written++;
        }

        return $written;
    }

    private function isCurrent(string $id, #[\SensitiveParameter] string $secret): bool
    {
        try {
            return hash_equals($secret, $this->copies->load($id)->reveal());
        } catch (\RuntimeException) {
            return false; // Missing, or under another ring.
        }
    }
}
