<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Support;

use Integrations\Adapters\Http\HostResolver;

class FakeHostResolver implements HostResolver
{
    /** @var list<string> */
    public array $lookups = [];

    /**
     * @param  array<string, list<string>>  $answers
     */
    public function __construct(private readonly array $answers) {}

    #[\Override]
    public function resolve(string $host): array
    {
        $this->lookups[] = $host;

        return $this->answers[$host] ?? [];
    }
}
