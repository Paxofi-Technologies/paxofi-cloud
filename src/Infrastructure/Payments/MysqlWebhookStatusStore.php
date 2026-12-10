<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Payments;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\WebhookStatusStore;
use PaxofiCloud\Domain\Payments\Gateway;

/** Webhooks received per gateway (payments ER-9): one row per gateway, updated in place. */
final readonly class MysqlWebhookStatusStore implements WebhookStatusStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';
    private const string EVENT = '/^[a-z]+([.][a-z_]+){1,2}$/';
    private const string REASON = '/^[a-z_]{1,32}$/';

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function genuine(Gateway $gateway, ?string $event, \DateTimeImmutable $at): void
    {
        $event = $event !== null && strlen($event) <= 48 && preg_match(self::EVENT, $event) === 1 ? $event : null;
        $this->connection->execute(
            'INSERT INTO gateway_webhook_status (gateway, last_genuine_at, last_genuine_event) VALUES (:gateway, :at, :event)
             ON DUPLICATE KEY UPDATE last_genuine_at = :at2, last_genuine_event = :event2',
            ['gateway' => $gateway->value, 'at' => self::time($at), 'event' => $event, 'at2' => self::time($at), 'event2' => $event],
        );
    }

    public function rejected(Gateway $gateway, string $reason, \DateTimeImmutable $at): void
    {
        $reason = preg_match(self::REASON, $reason) === 1 ? $reason : 'other';
        $this->connection->execute(
            'INSERT INTO gateway_webhook_status (gateway, last_rejected_at, last_rejected_reason) VALUES (:gateway, :at, :reason)
             ON DUPLICATE KEY UPDATE last_rejected_at = :at2, last_rejected_reason = :reason2',
            ['gateway' => $gateway->value, 'at' => self::time($at), 'reason' => $reason, 'at2' => self::time($at), 'reason2' => $reason],
        );
    }

    public function all(): array
    {
        $rows = [];
        foreach ($this->repository->fetchAll('SELECT gateway, last_genuine_at, last_genuine_event, last_rejected_at, last_rejected_reason FROM gateway_webhook_status') as $row) {
            $gateway = $row['gateway'] ?? null;
            if (is_string($gateway)) {
                $rows[$gateway] = $row;
            }
        }
        $out = [];
        foreach (Gateway::cases() as $gateway) {
            $row = $rows[$gateway->value] ?? [];
            $event = $row['last_genuine_event'] ?? null;
            $reason = $row['last_rejected_reason'] ?? null;
            $out[] = [
                'gateway' => $gateway->value,
                'last_genuine_at' => self::parse($row['last_genuine_at'] ?? null),
                'last_genuine_event' => is_string($event) && preg_match(self::EVENT, $event) === 1 ? $event : null,
                'last_rejected_at' => self::parse($row['last_rejected_at'] ?? null),
                'last_rejected_reason' => is_string($reason) && preg_match(self::REASON, $reason) === 1 ? $reason : null,
            ];
        }

        return $out;
    }

    private static function parse(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $at = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $value, new \DateTimeZone('UTC'))
            ?: \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));

        return $at === false ? null : $at;
    }

    private static function time(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
