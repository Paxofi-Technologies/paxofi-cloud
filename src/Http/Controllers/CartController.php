<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Cart\CartRefused;
use PaxofiCloud\Application\Cart\DomainCart;
use PaxofiCloud\Application\Hosting\HostingCart;
use PaxofiCloud\Application\Hosting\HostingOrderRefused;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Domain\Hosting\DomainSource;
use PaxofiCloud\Http\Authenticated;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestId;

/**
 * The signed-in customer's cart (THREAT-MODEL-COMMERCE.md CD-20):
 * GET /api/v1/cart, POST /api/v1/cart/domains {domain}, POST /api/v1/cart/hosting
 * {plan, cycle, domain, source} (THREAT-MODEL-HOSTING.md HO-7), POST /api/v1/cart/remove {id}.
 * The cart is the session's account's; prices in the reply are re-quoted now
 * and are a preview until checkout locks them (DX-6).
 */
final readonly class CartController
{
    public function __construct(private DomainCart $cart, private Sessions $sessions, private ?HostingCart $hosting = null)
    {
    }

    public function view(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }

        return self::json($this->cartOf($session->accountId));
    }

    public function addDomain(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $data = JsonBody::object($request);
        if ($data === null || array_keys($data) !== ['domain']) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            $this->cart->addDomain($session->accountId, $data['domain']);
        } catch (CartRefused $e) {
            return self::refused($request, $e);
        }

        return self::json($this->cartOf($session->accountId));
    }

    public function remove(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $data = JsonBody::object($request);
        if ($data === null || array_keys($data) !== ['id']) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            if ($this->hosting?->remove($session->accountId, $data['id']) !== true) {
                $this->cart->remove($session->accountId, $data['id']);
            }
        } catch (CartRefused $e) {
            return self::refused($request, $e);
        }

        return self::json($this->cartOf($session->accountId));
    }

    public function addHosting(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $data = JsonBody::object($request);
        $keys = $data === null ? [] : array_keys($data);
        sort($keys);
        $source = is_string($data['source'] ?? null) ? DomainSource::tryFrom($data['source']) : null;
        if ($data === null || $keys !== ['cycle', 'domain', 'plan', 'source'] || $source === null || !is_string($data['plan']) || !is_string($data['cycle'])) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            if ($this->hosting === null) {
                throw new HostingOrderRefused(HostingOrderRefused::UNAVAILABLE);
            }
            $this->hosting->add($session->accountId, $data['plan'], $data['cycle'], $data['domain'], $source, $this->cart->domains($session->accountId));
        } catch (HostingOrderRefused $e) {
            return ProblemDetails::response($e->reason === HostingOrderRefused::TOO_MANY ? 429 : 422, $e->reason, RequestId::of($request), headers: $e->retryAfter > 0 ? ['retry-after' => (string) $e->retryAfter] : []);
        }

        return self::json($this->cartOf($session->accountId));
    }

    /** @return array<string, mixed> domains and hosting plans with one total; both are previews until checkout (DX-6) */
    private function cartOf(string $accountId): array
    {
        $view = $this->cart->view($accountId);
        $view['hosting'] = $this->hosting?->view($accountId, array_column($view['lines'], 'domain')) ?? [];
        foreach ($view['hosting'] as $line) {
            if ($line['price'] !== null) {
                $view['total']['usd'] += $line['price']['usd'];
                $view['total']['ngn'] = $view['total']['ngn'] === null ? null : $view['total']['ngn'] + $line['price']['ngn'];
            }
        }

        return $view;
    }

    private static function refused(HttpRequest $request, CartRefused $e): HttpResponse
    {
        return match ($e->reason) {
            CartRefused::TOO_MANY => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]),
            CartRefused::LINE_NOT_FOUND => ProblemDetails::response(404, $e->reason, RequestId::of($request)),
            default => ProblemDetails::response(422, $e->reason, RequestId::of($request)),
        };
    }

    /** @param array<string, mixed> $body */
    private static function json(array $body): HttpResponse
    {
        return new Response(
            200,
            ['content-type' => 'application/json', 'cache-control' => 'no-store'],
            json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }
}
