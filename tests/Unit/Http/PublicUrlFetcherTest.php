<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\Http;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Integrations\Adapters\Http\PublicUrlFetcher;
use Integrations\Adapters\Tests\Support\LocalHttpServer;
use Integrations\Adapters\Tests\Support\RecordsFetches;
use Integrations\Adapters\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class PublicUrlFetcherTest extends TestCase
{
    use RecordsFetches;

    private const array PROXY_VARIABLES = ['HTTP_PROXY', 'http_proxy', 'HTTPS_PROXY', 'https_proxy', 'ALL_PROXY', 'all_proxy'];

    private ?LocalHttpServer $server = null;

    #[\Override]
    protected function tearDown(): void
    {
        $this->server?->stop();

        foreach (self::PROXY_VARIABLES as $name) {
            putenv($name);
        }

        parent::tearDown();
    }

    private function fetcher(): PublicUrlFetcher
    {
        return $this->app->make(PublicUrlFetcher::class);
    }

    /**
     * Starts the local server and routes files.example to it.
     */
    private function serve(): LocalHttpServer
    {
        $this->server = LocalHttpServer::start();
        $this->sendFetchesTo($this->server, ['files.example' => ['93.184.215.14']]);

        return $this->server;
    }

    private function url(string $path): string
    {
        $port = $this->server?->port ?? $this->fail('Call serve() first.');

        return "http://files.example:{$port}{$path}";
    }

    public function test_it_connects_directly_when_the_environment_names_a_proxy(): void
    {
        $unreachable = 'http://127.0.0.1:'.LocalHttpServer::freePort();
        foreach (self::PROXY_VARIABLES as $name) {
            putenv("{$name}={$unreachable}");
        }

        $this->serve();

        $this->assertSame('xxxxx', $this->fetcher()->get($this->url('/sized?bytes=5'), timeout: 5)->body());
        $this->assertSame('', $this->fetches[0]['proxy']);
    }

    public function test_it_connects_directly_when_the_application_sets_a_proxy(): void
    {
        $this->serve();
        Http::globalOptions(['proxy' => 'http://127.0.0.1:'.LocalHttpServer::freePort()]);

        $this->assertSame('xxxxx', $this->fetcher()->get($this->url('/sized?bytes=5'), timeout: 5)->body());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function bodiesAtTheLimit(): array
    {
        return [
            'with Content-Length' => ['/sized?bytes=1000'],
            'without Content-Length' => ['/streamed?bytes=1000'],
        ];
    }

    #[DataProvider('bodiesAtTheLimit')]
    public function test_it_downloads_a_body_at_the_size_limit(string $path): void
    {
        config(['integrations.adapters.max_download_bytes' => 1000]);
        $this->serve();

        $this->assertSame(str_repeat('x', 1000), $this->fetcher()->get($this->url($path), timeout: 5)->body());
    }

    public function test_it_refuses_a_body_whose_content_length_is_over_the_size_limit(): void
    {
        config(['integrations.adapters.max_download_bytes' => 1000]);
        $this->serve();
        $url = $this->url('/sized?bytes=1001');

        $this->assertBlocked(
            fn () => $this->fetcher()->get($url, timeout: 5),
            "Response from {$url} declares 1001 bytes, more than the download limit of 1000.",
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function bodiesOverTheLimitWithoutAnHonestLength(): array
    {
        return [
            'one byte over, without Content-Length' => ['/streamed?bytes=1001'],
            'endless, without Content-Length' => ['/endless'],
            'gzip that decodes past the limit' => ['/gzipped?bytes=100000'],
        ];
    }

    #[DataProvider('bodiesOverTheLimitWithoutAnHonestLength')]
    public function test_it_stops_the_transfer_once_the_body_passes_the_size_limit(string $path): void
    {
        config(['integrations.adapters.max_download_bytes' => 1000]);
        $this->serve();
        $url = $this->url($path);

        $this->assertBlocked(
            fn () => $this->fetcher()->get($url, timeout: 5),
            "Response from {$url} is larger than the download limit of 1000 bytes.",
        );
    }

    public function test_it_limits_decoded_bytes_when_the_application_turns_decoding_off(): void
    {
        config(['integrations.adapters.max_download_bytes' => 1000]);
        $this->serve();
        Http::globalOptions(['decode_content' => false]);
        $url = $this->url('/gzipped?bytes=100000');

        $this->assertBlocked(
            fn () => $this->fetcher()->get($url, timeout: 5),
            "Response from {$url} is larger than the download limit of 1000 bytes.",
        );
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidLimits(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
            'string' => ['1000'],
            'null' => [null],
        ];
    }

    #[DataProvider('invalidLimits')]
    public function test_it_uses_the_default_size_limit_when_the_configured_one_is_invalid(mixed $limit): void
    {
        config(['integrations.adapters.max_download_bytes' => $limit]);
        $this->serve();

        $this->assertSame(2000, strlen($this->fetcher()->get($this->url('/sized?bytes=2000'), timeout: 5)->body()));
    }

    public function test_it_never_sends_authorization_over_plain_http(): void
    {
        $this->fakeFetches(
            dns: ['files.example' => ['93.184.215.14']],
            responses: ['http://files.example/a' => Http::response('ok')],
        );

        $this->fetcher()->get('http://files.example/a', ['Authorization' => 'Bearer secret', 'Accept' => 'text/plain']);

        $this->assertArrayNotHasKey('Authorization', $this->fetches[0]['headers']);
        $this->assertSame(['text/plain'], $this->fetches[0]['headers']['Accept']);
    }

    public function test_it_drops_authorization_when_https_redirects_to_http_on_the_same_host(): void
    {
        $this->fakeFetches(
            dns: ['files.example' => ['93.184.215.14']],
            responses: [
                'https://files.example/a' => Http::response('', 302, ['Location' => 'http://files.example/a']),
                'http://files.example/a' => Http::response('ok'),
            ],
        );

        $this->fetcher()->get('https://files.example/a', ['Authorization' => 'Bearer secret']);

        $this->assertSame(['Bearer secret'], $this->fetches[0]['headers']['Authorization']);
        $this->assertArrayNotHasKey('Authorization', $this->fetches[1]['headers']);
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
