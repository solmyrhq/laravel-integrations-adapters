<?php

declare(strict_types=1);

namespace Integrations\Adapters\Http;

interface HostResolver
{
    /**
     * @return list<string> Every IPv4 and IPv6 address that $host resolves to, or [] if it does not resolve.
     */
    public function resolve(string $host): array;
}
