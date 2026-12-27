<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Hosting\Whm;

use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;
use PaxofiCloud\Integration\Provider\ProviderCredential;

/**
 * The everyday calls to a WHM server (THREAT-MODEL-HOSTING.md HO-4, HO-5, HO-75),
 * with that server's everyday token.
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

    private WhmCaller $caller;

    /**
     * @param \Closure(ProviderEndpoint, int): ProviderTransport $transport for one endpoint, with a time limit in seconds
     * @param \Closure(HostingServer): ?ProviderCredential $credential the token stored for this server, null when there is none
     */
    public function __construct(\Closure $transport, \Closure $credential, string $hostSuffix)
    {
        $this->caller = new WhmCaller($transport, $credential, $hostSuffix);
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

        return $this->caller->call($server, $function, $parameters, $writes ? self::WRITE_SECONDS : self::READ_SECONDS);
    }
}
