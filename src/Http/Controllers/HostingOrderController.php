<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Hosting\HostingDomains;
use PaxofiCloud\Application\Hosting\HostingOffer;
use PaxofiCloud\Application\Hosting\HostingOffers;
use PaxofiCloud\Application\Hosting\HostingOrderRefused;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Http\Authenticated;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestId;

/**
 * Choosing a hosting plan (THREAT-MODEL-HOSTING.md HO-7, HO-8):
 *   GET  /api/v1/hosting/plans                         the plans, their prices and the account's own domains
 *   GET  /api/v1/hosting/domain-proof?domain=          the TXT record and what the last reading said
 *   POST /api/v1/hosting/domain-proof {domain, check}  make the record, or ask for a reading
 * Our cost and the server package never appear here (CD-5).
 */
final readonly class HostingOrderController
{
    public function __construct(private HostingOffers $offers, private HostingDomains $domains, private Sessions $sessions)
    {
    }

    public function plans(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $open = $this->offers->openTo($session->accountId);
        $plans = [];
        foreach ($open ? $this->offers->all() : [] as $offer) {
            $plans[$offer->slug] ??= ['slug' => $offer->slug, 'name' => $offer->name, 'description' => $offer->description, 'label' => $offer->label->value, 'cycles' => []];
            $plans[$offer->slug]['cycles'][] = ['cycle' => $offer->cycle->value, 'months' => $offer->cycle->months()] + self::prices($offer);
        }

        return self::json([
            'available' => $open,
            'plans' => array_values($plans),
            'domains' => $open ? $this->domains->owned($session->accountId) : [],
        ]);
    }

    public function proof(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        try {
            $proof = $this->domains->proof($session->accountId, $request->query()['domain'] ?? null);
        } catch (HostingOrderRefused $e) {
            return self::refused($request, $e);
        }

        return $proof === null ? ProblemDetails::response(404, 'proof_not_found', RequestId::of($request)) : self::json(['proof' => $proof]);
    }

    public function prove(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $data = JsonBody::object($request);
        if ($data === null || array_diff(array_keys($data), ['domain', 'check']) !== [] || !is_string($data['domain'] ?? null) || !is_bool($data['check'] ?? false)) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            if (!$this->offers->openTo($session->accountId)) {
                throw new HostingOrderRefused(HostingOrderRefused::UNAVAILABLE);
            }

            return self::json(['proof' => $this->domains->prove($session->accountId, $data['domain'], $data['check'] ?? false)]);
        } catch (HostingOrderRefused $e) {
            return self::refused($request, $e);
        }
    }

    /** @return array<string, array{first: int, renewal: int}> */
    private static function prices(HostingOffer $offer): array
    {
        $prices = [];
        foreach (Currency::cases() as $currency) {
            $price = $offer->price($currency);
            $prices[strtolower($currency->value)] = ['first' => $price->firstTerm->minorUnits, 'renewal' => $price->renewal->minorUnits];
        }

        return $prices;
    }

    private static function refused(HttpRequest $request, HostingOrderRefused $e): HttpResponse
    {
        return ProblemDetails::response($e->reason === HostingOrderRefused::TOO_MANY ? 429 : 422, $e->reason, RequestId::of($request), headers: $e->retryAfter > 0 ? ['retry-after' => (string) $e->retryAfter] : []);
    }

    /** @param array<string, mixed> $body */
    private static function json(array $body): HttpResponse
    {
        return new Response(200, ['content-type' => 'application/json', 'cache-control' => 'no-store'], json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
