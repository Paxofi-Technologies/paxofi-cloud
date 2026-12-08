<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Registrar;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\ApiCheckStore;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\ProviderSyncRequests;
use PaxofiCloud\Application\Contracts\RegistrarApiProbe;

/**
 * The read-only registrar API check (THREAT-MODEL-DOMAIN-PRICING.md GO-10):
 * each fixed read call once, keeping only status, outcome, content family,
 * size and the value-free shape of the reply. It registers, renews and spends
 * nothing. Runs in the provider worker when the admin console asks for it,
 * on its own request queue (`<provider>_api`), so it never claims a price sync.
 */
final readonly class RegistrarApiCheck
{
    public function __construct(
        private RegistrarApiProbe $probe,
        private ApiCheckStore $store,
        private ProviderSyncRequests $requests,
        private AuditTrail $audit,
        private Clock $clock,
        private Logger $logger,
    ) {
    }

    public static function queue(string $provider): string
    {
        return $provider . '_api';
    }

    /**
     * Runs once for every waiting request from the admin console, however many there are.
     *
     * @phpstan-impure
     */
    public function runIfRequested(): ?ApiCheckRun
    {
        if ($this->requests->claimAll(self::queue($this->probe->provider()), $this->clock->now()) === 0) {
            return null;
        }

        return $this->run('manual');
    }

    /** @param 'manual'|'cli' $trigger */
    public function run(string $trigger): ApiCheckRun
    {
        $id = bin2hex(random_bytes(16));
        $checkedAt = $this->clock->now();
        $provider = $this->probe->provider();
        $items = [];
        try {
            foreach ($this->probe->operations() as $operation) {
                $items[] = $this->probe->probe($operation);
            }
        } catch (RegistrarUnavailable $e) {
            $run = new ApiCheckRun($id, $provider, $trigger, $checkedAt, $e->reason, []);
            $this->store->save($run);
            $details = ['provider' => $provider, 'kind' => 'api_check', 'trigger' => $trigger, 'reason' => $e->reason];
            $this->audit->record(AuditEventType::PROVIDER_PRICES_CHECK_FAILED, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), details: $details);
            $this->logger->warning('provider_api.check_failed', $details);

            return $run;
        }

        $run = new ApiCheckRun($id, $provider, $trigger, $checkedAt, null, $items);
        $this->store->save($run);
        $details = ['provider' => $provider, 'kind' => 'api_check', 'trigger' => $trigger, 'calls' => count($items), 'ok' => $run->ok()];
        $this->audit->record(AuditEventType::PROVIDER_PRICES_CHECKED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), details: $details);
        $this->logger->info('provider_api.checked', $details);

        return $run;
    }
}
