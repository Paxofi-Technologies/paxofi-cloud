<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Payments;

use Paxofi\Core\Contracts\Connection;
use PaxofiCloud\Application\Payments\Transfers\TransferReference;
use PaxofiCloud\Domain\Payments\Gateway;

/**
 * Writes a transfer to check (THREAT-MODEL-PAYMENTS.md BT-5, BT-11), once per
 * gateway reference. Shared by the webhook (payments-web) and the nightly
 * comparison (payments worker); neither can credit anything with it.
 */
final readonly class MysqlTransferReceipts
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(private Connection $connection)
    {
    }

    /**
     * @param 'webhook'|'reconciliation' $source
     * @return bool false when the reference was already recorded
     */
    public function record(Gateway $gateway, string $reference, string $source, ?string $payloadSha256, \DateTimeImmutable $now): bool
    {
        if ($gateway !== Gateway::Paystack || TransferReference::valid($reference) === null
            || ($payloadSha256 !== null && preg_match('/^[0-9a-f]{64}$/D', $payloadSha256) !== 1)) {
            throw new \InvalidArgumentException('Not a transfer to record.');
        }
        $at = $now->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
        // Not INSERT IGNORE, which would also hide a broken CHECK: only the unique reference makes a repeat harmless.
        try {
            $this->connection->execute(
                "INSERT INTO bank_transfer_receipts (id, gateway, gateway_reference, source, payload_sha256, state, next_check_at, received_at, state_changed_at)
                 VALUES (:id, :gateway, :reference, :source, :sha, 'pending', :next, :at, :changed)",
                ['id' => bin2hex(random_bytes(16)), 'gateway' => $gateway->value, 'reference' => $reference, 'source' => $source, 'sha' => $payloadSha256, 'next' => $at, 'at' => $at, 'changed' => $at],
            );
        } catch (\RuntimeException $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === 1062 && str_contains($cause->getMessage(), 'uq_bank_transfer_receipts_reference')) {
                    return false;
                }
            }
            throw $e;
        }

        return true;
    }
}
