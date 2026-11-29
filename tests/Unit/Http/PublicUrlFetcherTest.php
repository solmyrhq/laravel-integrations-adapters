<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\Http;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Integrations\Adapters\Http\PublicUrlFetcher;
use Integrations\Adapters\Tests\Support\RecordsFetches;
use Integrations\Adapters\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class PublicUrlFetcherTest extends TestCase
{
    use RecordsFetches;

    private function fetcher(): PublicUrlFetcher
    {
        return $this->app->make(PublicUrlFetcher::class);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonGlobalAddresses(): array
    {
        return [
            'loopback' => ['127.0.0.1'],
            'private' => ['192.168.1.10'],
            'link-local metadata' => ['169.254.169.254'],
            'shared address space (Tailscale, CGNAT)' => ['100.100.100.100'],
            'benchmarking' => ['198.18.0.1'],
            'IPv6 loopback' => ['::1'],
            'IPv6 unique local' => ['fd7a:115c:a1e0::1'],
            'IPv4-mapped loopback' => ['::ffff:127.0.0.1'],
            '6to4 wrapping loopback' => ['2002:7f00:1::'],
        ];
    }

    #[DataProvider('nonGlobalAddresses')]
    public function test_it_refuses_a_name_that_resolves_to_a_non_global_address(string $ip): void
    {
        $this->fakeFetches(dns: ['files.example' => [$ip]], responses: []);

        $this->assertBlocked(fn () => $this->fetcher()->get('https://files.example/a'));

        $this->assertSame([], $this->fetches);
    }

    public function test_it_refuses_a_literal_private_address_in_the_first_url(): void
    {
        $this->fakeFetches(dns: [], responses: []);

        $this->assertBlocked(fn () => $this->fetcher()->get('http://[::1]:8080/a'));

        $this->assertSame([], $this->fetches);
    }

    public function test_it_refuses_a_name_that_does_not_resolve(): void
    {
        $this->fakeFetches(dns: [], responses: []);

        $this->assertBlocked(
            fn () => $this->fetcher()->get('https://missing.example/a'),
            'Cannot resolve hostname: missing.example',
        );
    }

    public function test_it_resolves_a_relative_redirect_against_the_current_url(): void
    {
        $this->fakeFetches(
            dns: ['files.example' => ['93.184.215.14']],
            responses: [
                'https://files.example/dir/a' => Http::response('', 301, ['Location' => '../b?v=2']),
                'https://files.example/b?v=2' => Http::response('moved'),
            ],
        );

        $this->assertSame('moved', $this->fetcher()->get('https://files.example/dir/a')->body());
    }

    public function test_it_does_not_pin_a_literal_address(): void
    {
        $this->fakeFetches(dns: [], responses: ['https://93.184.215.14/a' => Http::response('ok')]);

        $this->fetcher()->get('https://93.184.215.14/a');

        $this->assertArrayNotHasKey(CURLOPT_RESOLVE, $this->fetches[0]['curl']);
    }

    public function test_it_pins_a_non_default_port(): void
    {
        $this->fakeFetches(
            dns: ['files.example' => ['93.184.215.14']],
            responses: ['http://files.example:8080/a' => Http::response('ok')],
        );

        $this->fetcher()->get('http://files.example:8080/a');

        $this->assertSame(['files.example:8080:93.184.215.14'], $this->fetches[0]['curl'][CURLOPT_RESOLVE]);
    }

    public function test_it_stops_after_the_redirect_limit(): void
    {
        $responses = [];
        for ($i = 0; $i <= PublicUrlFetcher::MAX_REDIRECTS; $i++) {
            $responses["https://files.example/{$i}"] = Http::response('', 302, ['Location' => '/'.($i + 1)]);
        }

        $this->fakeFetches(dns: ['files.example' => ['93.184.215.14']], responses: $responses);

        $this->assertBlocked(
            fn () => $this->fetcher()->get('https://files.example/0'),
            'Stopped after '.PublicUrlFetcher::MAX_REDIRECTS.' redirects from https://files.example/0.',
        );

        $this->assertCount(PublicUrlFetcher::MAX_REDIRECTS + 1, $this->fetches);
    }

    public function test_it_refuses_a_redirect_to_another_scheme(): void
    {
        $this->fakeFetches(
            dns: ['files.example' => ['93.184.215.14']],
            responses: ['https://files.example/a' => Http::response('', 302, ['Location' => 'file:///etc/passwd'])],
        );

        $this->assertBlocked(
            fn () => $this->fetcher()->get('https://files.example/a'),
            "Refusing to fetch a URL with the scheme 'file'.",
        );
    }

    public function test_it_refuses_a_redirect_without_a_location(): void
    {
        $this->fakeFetches(
            dns: ['files.example' => ['93.184.215.14']],
            responses: ['https://files.example/a' => Http::response('', 302)],
        );

        $this->assertBlocked(
            fn () => $this->fetcher()->get('https://files.example/a'),
            'Redirect from https://files.example/a has no Location header.',
        );
    }

    public function test_it_throws_on_an_error_status(): void
    {
        $this->fakeFetches(
            dns: ['files.example' => ['93.184.215.14']],
            responses: ['https://files.example/a' => Http::response('gone', 404)],
        );

        $this->expectException(RequestException::class);

        $this->fetcher()->get('https://files.example/a');
    }
}
