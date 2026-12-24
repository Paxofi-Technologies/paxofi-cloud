<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Dns;

use PaxofiCloud\Application\Monitoring\MonitoredService;
use PaxofiCloud\Integration\Provider\Http\ProviderHttpClient;

/** DNS_SERVER_ADDRESSES (THREAT-MODEL-SERVICE-STATUS.md SS-16): the public IPv4 addresses of ns1, ns2 and ns3, in that order. */
final class NameServerAddresses
{
    /**
     * @return array<string, string> address by MonitoredService value; empty when the setting is
     * @throws \InvalidArgumentException unless it is empty or three different public IPv4 addresses
     */
    public static function fromSetting(string $setting): array
    {
        if (trim($setting) === '') {
            return [];
        }
        $services = [MonitoredService::NameServer1, MonitoredService::NameServer2, MonitoredService::NameServer3];
        $list = array_map(trim(...), explode(',', $setting));
        if (count($list) !== count($services) || count(array_unique($list)) !== count($services)) {
            throw new \InvalidArgumentException('DNS_SERVER_ADDRESSES must list three different addresses, ns1 first.');
        }
        $addresses = [];
        foreach ($services as $i => $service) {
            if (filter_var($list[$i], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false || !ProviderHttpClient::isPublicAddress($list[$i])) {
                throw new \InvalidArgumentException('DNS_SERVER_ADDRESSES must hold public IPv4 addresses only.');
            }
            $addresses[$service->value] = $list[$i];
        }

        return $addresses;
    }
}
