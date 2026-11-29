<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit;

use Illuminate\Foundation\Application;
use Integrations\Adapters\Http\DnsHostResolver;
use Integrations\Adapters\Http\HostResolver;
use Integrations\Adapters\IntegrationAdaptersServiceProvider;
use Integrations\Adapters\Tests\Support\FakeHostResolver;
use Integrations\Adapters\Tests\TestCase;

class IntegrationAdaptersServiceProviderTest extends TestCase
{
    /**
     * @param  Application  $app
     */
    #[\Override]
    protected function getAdapterProviders($app): array
    {
        return [IntegrationAdaptersServiceProvider::class];
    }

    public function test_it_resolves_host_names_through_dns_by_default(): void
    {
        $this->assertInstanceOf(DnsHostResolver::class, $this->app->make(HostResolver::class));
    }

    public function test_it_keeps_a_resolver_that_the_application_bound_first(): void
    {
        $app = $this->app;
        $fake = new FakeHostResolver([]);
        $app->instance(HostResolver::class, $fake);

        (new IntegrationAdaptersServiceProvider($app))->register();

        $this->assertSame($fake, $app->make(HostResolver::class));
    }
}
