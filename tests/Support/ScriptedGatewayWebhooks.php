<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\GatewayWebhooks;
use PaxofiCloud\Application\Payments\RefundHint;
use PaxofiCloud\Application\Payments\TransferHint;
use PaxofiCloud\Application\Payments\WebhookHint;
use PaxofiCloud\Domain\Payments\Gateway;

/** Webhooks whose check answers from a script: a result to return, or a Throwable to throw. */
final class ScriptedGatewayWebhooks implements GatewayWebhooks
{
    /** @var \Closure(string, array<string, string>): (WebhookHint|RefundHint|TransferHint|\Throwable|null)|null */
    public ?\Closure $webhookAnswer = null;

    public function hint(Gateway $gateway, string $rawBody, array $headers): WebhookHint|RefundHint|TransferHint|null
    {
        $answer = $this->webhookAnswer !== null ? ($this->webhookAnswer)($rawBody, $headers) : null;
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return $answer;
    }
}
