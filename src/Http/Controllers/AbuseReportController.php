<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Abuse\AbuseReportRefused;
use PaxofiCloud\Application\Abuse\AbuseReports;
use PaxofiCloud\Application\Identity\Challenge\ChallengeGate;
use PaxofiCloud\Application\Identity\Challenge\ChallengeRequired;
use PaxofiCloud\Application\Identity\Challenge\ChallengeUnavailable;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * The public abuse report form (THREAT-MODEL-ABUSE-REPORTS.md). No session.
 *   GET  /api/v1/abuse-reports   {open}: whether the form can be used now
 *   POST /api/v1/abuse-reports   {kind, address, details, name, email}; answers with the reference only
 */
final readonly class AbuseReportController
{
    private const array FIELDS = ['kind', 'address', 'details', 'name', 'email', ChallengeGate::FIELD];

    public function __construct(private AbuseReports $reports)
    {
    }

    public function state(): HttpResponse
    {
        return self::json(200, ['open' => $this->reports->open()]);
    }

    public function report(HttpRequest $request): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(400, 'malformed_json', RequestId::of($request));
        }
        if (array_diff(array_keys($data), self::FIELDS) !== []) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request), errors: ['_unknown' => 'unknown_field']);
        }
        try {
            return self::json(201, ['reference' => $this->reports->report($data, RequestClient::of($request))]);
        } catch (AbuseReportRefused $e) {
            return ProblemDetails::response($e->status(), $e->reason, RequestId::of($request), headers: $e->status() === 429 ? ['retry-after' => (string) max(1, $e->retryAfter)] : [], errors: $e->errors);
        } catch (ChallengeRequired) {
            return ProblemDetails::response(403, 'challenge_required', RequestId::of($request));
        } catch (ChallengeUnavailable) {
            return ProblemDetails::response(503, 'challenge_unavailable', RequestId::of($request), headers: ['retry-after' => '30']);
        }
    }

    /** @param array<string, mixed> $data */
    private static function json(int $status, array $data): HttpResponse
    {
        return new Response($status, ['content-type' => 'application/json', 'cache-control' => 'no-store'], json_encode($data, JSON_THROW_ON_ERROR));
    }
}
