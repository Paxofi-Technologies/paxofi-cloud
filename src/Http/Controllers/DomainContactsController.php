<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Audit\Countries;
use PaxofiCloud\Application\Domains\Contacts\DomainContacts;
use PaxofiCloud\Application\Domains\Contacts\DomainContactsRefused;
use PaxofiCloud\Application\Identity\Mfa\InvalidMfaInput;
use PaxofiCloud\Application\Identity\Mfa\MfaNotEnabled;
use PaxofiCloud\Application\Identity\Mfa\MfaSettings;
use PaxofiCloud\Application\Identity\Mfa\MfaThrottled;
use PaxofiCloud\Application\Identity\Mfa\MfaUnavailable;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Http\Authenticated;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * A domain's registrant contact (THREAT-MODEL-PROVISIONING.md §4.38):
 *   GET  /api/v1/domains/contact?domain_id=        the contact we last sent and the newest change (PV-327)
 *   POST /api/v1/domains/contact {domain_id, contact, contact_consent} change it, after a step-up (PV-322 to PV-325)
 * A refusal carries a fixed code and, for a bad field, its plain message; never a value.
 */
final readonly class DomainContactsController
{
    private const array PROOF = ['password' => true, 'code' => true, 'recovery_code' => true];

    public function __construct(private DomainContacts $contacts, private Sessions $sessions, private MfaSettings $stepUp)
    {
    }

    public function view(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $domainId = $request->query()['domain_id'] ?? null;
        if (!is_string($domainId)) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        $page = $this->contacts->view($session->identityId, $session->accountId, $domainId);

        return $page === null
            ? ProblemDetails::response(404, DomainContactsRefused::NOT_FOUND, RequestId::of($request))
            : self::json(200, ['contact' => $page->toArray(), 'countries' => self::countries()]);
    }

    public function change(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        $client = RequestClient::of($request);
        $proof = array_intersect_key($data, self::PROOF);
        // PV-323: a fresh step-up, as for transfer out.
        try {
            $this->stepUp->domainStepUp($session->identityId, $proof, $client, 'domain_contact_change');
        } catch (InvalidMfaInput $e) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request), errors: $e->errors);
        } catch (MfaThrottled $e) {
            return ProblemDetails::response(429, 'too_many_attempts', RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfterSeconds]);
        } catch (MfaUnavailable) {
            return ProblemDetails::response(503, 'mfa_unavailable', RequestId::of($request));
        } catch (MfaNotEnabled) {
            // PV-393: a registrant change needs two-step verification on, unless staff allow password-only changes.
            return ProblemDetails::response(403, 'two_step_required', RequestId::of($request));
        }
        try {
            return self::json(202, ['contact' => $this->contacts->request($session->identityId, $session->accountId, $client, array_diff_key($data, $proof))->toArray()]);
        } catch (DomainContactsRefused $e) {
            $status = match ($e->reason) {
                DomainContactsRefused::MALFORMED => 400,
                DomainContactsRefused::NOT_ALLOWED => 403,
                DomainContactsRefused::NOT_FOUND => 404,
                DomainContactsRefused::PENDING, DomainContactsRefused::UNCHANGED, DomainContactsRefused::UNAVAILABLE, DomainContactsRefused::RECENT_EMAIL_CHANGE, DomainContactsRefused::RECENT_RECOVERY,
                DomainContactsRefused::CONTACT_SUPPORT, DomainContactsRefused::SUSPENDED, DomainContactsRefused::RECENTLY_LINKED => 409,
                DomainContactsRefused::TOO_MANY => 429,
                default => 422,
            };
            $headers = $status === 429 ? ['retry-after' => (string) max(1, $e->retryAfter)] : [];

            return ProblemDetails::response($status, $e->reason, RequestId::of($request), headers: $headers, errors: $e->errors);
        }
    }

    /** @return list<array{code: string, name: string}> the form's country list, as on the billing page */
    private static function countries(): array
    {
        $countries = [];
        foreach (Countries::all() as $code => $name) {
            $countries[] = ['code' => $code, 'name' => $name];
        }

        return $countries;
    }

    /** @param array<string, mixed> $body */
    private static function json(int $status, array $body): HttpResponse
    {
        return new Response(
            $status,
            ['content-type' => 'application/json', 'cache-control' => 'no-store'],
            json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }
}
