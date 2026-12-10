<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\WebhookStatusStore;
use PaxofiCloud\Domain\Payments\Gateway;

/** Records webhook status writes (payments ER-9). */
final class InMemoryWebhookStatusStore implements WebhookStatusStore
{
    /** @var list<array{string, string, ?string}> kind, gateway, event or reason */
    public array $writes = [];
    public bool $fail = false;

    public function genuine(Gateway $gateway, ?string $event, \DateTimeImmutable $at): void
    {
        if ($this->fail) {
            throw new \RuntimeException('database down');
        }
        $this->writes[] = ['genuine', $gateway->value, $event];
    }

    public function rejected(Gateway $gateway, string $reason, \DateTimeImmutable $at): void
    {
        if ($this->fail) {
            throw new \RuntimeException('database down');
        }
        $this->writes[] = ['rejected', $gateway->value, $reason];
    }

    public function all(): array
    {
        return [];
    }
}
