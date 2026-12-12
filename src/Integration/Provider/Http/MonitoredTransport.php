<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Provider\Http;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\ServiceCallLog;
use PaxofiCloud\Application\Monitoring\CallOutcome;
use PaxofiCloud\Application\Monitoring\MonitoredService;
use PaxofiCloud\Integration\Provider\ProviderCredential;

/**
 * Records how each real call to a monitored service ended
 * (THREAT-MODEL-SERVICE-STATUS.md SS-2, SS-3): the service, the outcome
 * class from the HTTP status, the code and the time taken. Never the URL,
 * query, body, headers or error text. The inner transport's response or
 * exception is passed back unchanged; recording cannot fail the call.
 */
final readonly class MonitoredTransport implements ProviderTransport
{
    /** @var array<string, MonitoredService> by base URL */
    private array $services;

    /** @param list<array{0: ProviderEndpoint, 1: MonitoredService}> $services the endpoints to record; calls to any other base URL pass through unrecorded */
    public function __construct(
        private ProviderTransport $inner,
        private ServiceCallLog $log,
        private Clock $clock,
        array $services,
    ) {
        $byUrl = [];
        foreach ($services as [$endpoint, $service]) {
            $byUrl[$endpoint->baseUrl] = $service;
        }
        $this->services = $byUrl;
    }

    public function send(string $baseUrl, ProviderRequest $request, ProviderCredential $credential): ProviderResponse
    {
        $service = $this->services[$baseUrl] ?? null;
        if ($service === null) {
            return $this->inner->send($baseUrl, $request, $credential);
        }
        $start = hrtime(true);
        try {
            $response = $this->inner->send($baseUrl, $request, $credential);
        } catch (TransportFailure $e) {
            $this->record($service, CallOutcome::NoResponse, 0, $start);
            throw $e;
        }
        $this->record($service, CallOutcome::fromHttpStatus($response->status), $response->status, $start);

        return $response;
    }

    private function record(MonitoredService $service, CallOutcome $outcome, int $code, int|float $start): void
    {
        try {
            $this->log->record($service, $outcome, $code, (int) ((hrtime(true) - $start) / 1_000_000), $this->clock->now());
        } catch (\Throwable) {
            // SS-3: never let status recording change what the caller sees.
        }
    }
}
