<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Hosting\Whm;

use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Domain\Providers\ProviderConnection;
use PaxofiCloud\Integration\Provider\ProviderCredential;

/** The reseller user and API token of one server (THREAT-MODEL-HOSTING.md HO-5), as WHM's `Authorization: whm user:token` header takes them. */
final class WhmCredential
{
    private const string TOKEN_FORMAT = '/^[A-Za-z0-9]{16,128}$/D';

    /** @throws HostingServerUnreadable when the stored value is not a reseller user and a token */
    public static function header(ProviderCredential $stored): ProviderCredential
    {
        $value = json_decode($stored->reveal(), true);
        $user = is_array($value) ? ($value['username'] ?? null) : null;
        $token = is_array($value) ? ($value['token'] ?? null) : null;
        if (!is_string($user) || !is_string($token) || preg_match(ProviderConnection::WHM_USER_FORMAT, $user) !== 1 || preg_match(self::TOKEN_FORMAT, $token) !== 1) {
            throw new HostingServerUnreadable(HostingServerUnreadable::REFUSED);
        }

        return new ProviderCredential($stored->credentialId, $user . ':' . $token);
    }

    private function __construct()
    {
    }
}
