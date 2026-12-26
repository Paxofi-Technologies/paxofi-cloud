<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Hosting\Whm;

use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerHostName;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderRequest;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;
use PaxofiCloud\Integration\Provider\Http\TransportFailure;
use PaxofiCloud\Integration\Provider\ProviderCredential;

/**
 * The one way to a WHM server (THREAT-MODEL-HOSTING.md HO-4, HO-5, HO-75):
 * WHM API 1 at `https://whm.<server>/json-api/`, with that server's own token.
 * The server's name is checked against our suffix again just before the token
 * is opened. An answer is untrusted input: only its `data` goes on, and its
 * own words (`metadata.reason`, `metadata.output`) are never read or kept.
 */
final readonly class WhmClient
{
    /** Creating an account can take most of a minute; nothing else should. */
    public const int WRITE_SECONDS = 60;
    public const int READ_SECONDS = 20;
    public const int MAX_RESPONSE_BYTES = 4 * 1_048_576;
    /** Every call there is. Nothing here deletes an account (HO-5, HO-55) or reads a private key (HO-20). */
    private const array CALLS = [
        'listaccts' => false,
        'listpkgs' => false,
        'getdiskusage' => false,
        'showbw' => false,
        'uapi_cpanel' => false,
        'verify_new_username' => false,
        'create_user_session' => false,
        'start_autossl_check_for_one_user' => true,
        'createacct' => true,
        'changepackage' => true,
        'suspendacct' => true,
        'unsuspendacct' => true,
    ];
    /** The account's own cPanel calls we make, all of them readings (HO-79): `EmailAuth` can also hand out private keys. */
    private const array UAPI = ['StatsBar::get_stats', 'DomainInfo::list_domains', 'EmailAuth::validate_current_spfs', 'EmailAuth::validate_current_dkims'];

    /**
     * @param \Closure(ProviderEndpoint, int): ProviderTransport $transport for one endpoint, with a time limit in seconds
     * @param \Closure(HostingServer): ?ProviderCredential $credential the token stored for this server, null when there is none
     */
    public function __construct(private \Closure $transport, private \Closure $credential, private string $hostSuffix)
    {
    }

    public static function endpoint(string $hostName): ProviderEndpoint
    {
        return new ProviderEndpoint('https://whm.' . $hostName, 'Authorization', 'whm');
    }

    /**
     * @param array<string, string|int> $parameters
     * @return array<array-key, mixed> the answer's `data`; empty for a call that has none
     * @throws HostingServerUnreadable
     */
    public function call(HostingServer $server, string $function, array $parameters = []): array
    {
        $writes = self::CALLS[$function] ?? throw new \LogicException('This WHM call is not allowed.');
        if ($function === 'uapi_cpanel' && !in_array(($parameters['cpanel.module'] ?? '') . '::' . ($parameters['cpanel.function'] ?? ''), self::UAPI, true)) {
            throw new \LogicException('This cPanel call is not allowed.');
        }
        if (!ServerHostName::isOurs($server->hostName, $this->hostSuffix)) {
            throw new HostingServerUnreadable(HostingServerUnreadable::REFUSED);
        }
        $credential = ($this->credential)($server);
        if ($credential === null) {
            throw new HostingServerUnreadable(HostingServerUnreadable::NO_TOKEN);
        }
        $endpoint = self::endpoint($server->hostName);
        try {
            $response = ($this->transport)($endpoint, $writes ? self::WRITE_SECONDS : self::READ_SECONDS)->send(
                $endpoint->baseUrl,
                ProviderRequest::get('/json-api/' . $function, ['api.version' => 1] + $parameters),
                WhmCredential::header($credential),
            );
        } catch (TransportFailure) {
            throw new HostingServerUnreadable(HostingServerUnreadable::UNREACHABLE);
        }
        if ($response->status === 401 || $response->status === 403) {
            throw new HostingServerUnreadable(HostingServerUnreadable::REFUSED);
        }
        if ($response->status === 429 || $response->status >= 500) {
            throw new HostingServerUnreadable(HostingServerUnreadable::UNREACHABLE);
        }

        return self::data($response->status, $response->body, $function);
    }

    /** @return array<array-key, mixed> */
    private static function data(int $status, string $body, string $function): array
    {
        $answer = $status === 200 ? json_decode($body, true, 32) : null;
        $metadata = is_array($answer) ? ($answer['metadata'] ?? null) : null;
        if (!is_array($answer) || !is_array($metadata) || ($metadata['command'] ?? null) !== $function || !in_array($metadata['result'] ?? null, [0, 1, '0', '1'], true)) {
            throw new HostingServerUnreadable(HostingServerUnreadable::BAD_ANSWER);
        }
        if ((int) $metadata['result'] === 0) {
            throw new HostingServerUnreadable(HostingServerUnreadable::REFUSED);
        }
        $data = $answer['data'] ?? [];

        return is_array($data) ? $data : throw new HostingServerUnreadable(HostingServerUnreadable::BAD_ANSWER);
    }
}
