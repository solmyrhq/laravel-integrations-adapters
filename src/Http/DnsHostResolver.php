<?php

declare(strict_types=1);

namespace Integrations\Adapters\Http;

use function Safe\dns_get_record;

class DnsHostResolver implements HostResolver
{
    #[\Override]
    public function resolve(string $host): array
    {
        $ips = [
            ...self::extractIps(dns_get_record($host, DNS_A), 'ip'),
            ...self::extractIps(dns_get_record($host, DNS_AAAA), 'ipv6'),
        ];

        return array_values(array_unique($ips));
    }

    /**
     * @param  list<mixed>  $records
     * @return list<string>
     */
    private static function extractIps(array $records, string $key): array
    {
        $ips = [];

        foreach ($records as $record) {
            if (is_array($record) && array_key_exists($key, $record) && is_string($record[$key])) {
                $ips[] = $record[$key];
            }
        }

        return $ips;
    }
}
