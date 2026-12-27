<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Hosting\Whm;

use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;
use PaxofiCloud\Integration\Provider\ProviderCredential;

/**
 * The one client that can delete an account (THREAT-MODEL-HOSTING.md HO-88),
 * with the server's second token, and the two readings that go before it.
 */
final readonly class WhmRemovalClient
{
    public const int READ_SECONDS = 20;
    /** Longer than this and the answer counts as lost: the account is looked at, never deleted twice (HO-89). */
    public const int REMOVE_SECONDS = 60;
    /** Every call there is. */
    private const array CALLS = ['listaccts' => self::READ_SECONDS, 'backup_set_list_combined' => self::READ_SECONDS, 'removeacct' => self::REMOVE_SECONDS];

    private WhmCaller $caller;

    /**
     * @param \Closure(ProviderEndpoint, int): ProviderTransport $transport for one endpoint, with a time limit in seconds
     * @param \Closure(HostingServer): ?ProviderCredential $credential the token for deleting on this server, null when there is none
     */
    public function __construct(\Closure $transport, \Closure $credential, string $hostSuffix)
    {
        $this->caller = new WhmCaller($transport, $credential, $hostSuffix);
    }

    /**
     * @param array<string, string|int> $parameters
     * @return array<array-key, mixed>
     * @throws HostingServerUnreadable
     */
    public function call(HostingServer $server, string $function, array $parameters = []): array
    {
        return $this->caller->call($server, $function, $parameters, self::CALLS[$function] ?? throw new \LogicException('This WHM call is not allowed.'));
    }
}
