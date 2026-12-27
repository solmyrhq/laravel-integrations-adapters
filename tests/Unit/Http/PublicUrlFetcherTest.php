<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\Http;

use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Integrations\Adapters\Http\PublicUrlFetcher;
use Integrations\Adapters\Tests\Support\LocalHttpServer;
use Integrations\Adapters\Tests\Support\RecordsFetches;
use Integrations\Adapters\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;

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

    public function test_it_uses_the_pinned_connection_when_the_application_turns_on_streaming(): void
    {
        $this->serve();
        Http::globalOptions(['stream' => true]);

        $this->assertSame('xxxxx', $this->fetcher()->get($this->url('/sized?bytes=5'), timeout: 5)->body());
    }

    public function test_it_limits_the_body_when_the_application_turns_on_streaming(): void
    {
        config(['integrations.adapters.max_download_bytes' => 1000]);
        $this->serve();
        Http::globalOptions(['stream' => true]);
        $url = $this->url('/endless');

        $this->assertBlocked(
            fn () => $this->fetcher()->get($url, timeout: 5),
            "Response from {$url} is larger than the download limit of 1000 bytes.",
        );
    }

    public function test_it_refuses_curl_options_from_the_application(): void
    {
        $this->fakeFetches(
            dns: ['files.example' => ['93.184.215.14']],
            responses: ['https://files.example/a' => Http::response('ok')],
        );
        Http::globalOptions(['curl' => [CURLOPT_CONNECT_TO => ['::127.0.0.1:']]]);

        $this->assertBlocked(
            fn () => $this->fetcher()->get('https://files.example/a'),
            "Refusing to fetch a URL while the application's HTTP client options set 'curl'.",
        );

        $this->assertSame([], $this->fetches);
    }

    public function test_it_refuses_a_handler_from_the_application(): void
    {
        $this->fakeFetches(
            dns: ['files.example' => ['93.184.215.14']],
            responses: ['https://files.example/a' => Http::response('ok')],
        );
        $handled = [];
        Http::globalOptions(['handler' => static function (RequestInterface $request) use (&$handled): PromiseInterface {
            $handled[] = (string) $request->getUri();

            return Create::promiseFor(new Psr7Response(200, [], 'unpinned'));
        }]);

        $this->assertBlocked(
            fn () => $this->fetcher()->get('https://files.example/a'),
            "Refusing to fetch a URL while the application's HTTP client options set 'handler'.",
        );

        $this->assertSame([], $handled);
        $this->assertSame([], $this->fetches);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function refusedOptions(): array
    {
        return [
            'client certificate' => ['cert', '/etc/ssl/private/client.pem'],
            'client key' => ['ssl_key', '/etc/ssl/private/client.key'],
            'cookie jar' => ['cookies', new CookieJar],
            'query string' => ['query', ['api_key' => 'secret']],
            'debug output' => ['debug', true],
            'base URI' => ['base_uri', 'https://internal.example/'],
            'stream context' => ['stream_context', ['http' => ['proxy' => 'tcp://127.0.0.1:3128']]],
            'an option the fetcher does not know' => ['x_tenant', 'acme'],
        ];
    }

    #[DataProvider('refusedOptions')]
    public function test_it_refuses_an_option_that_it_does_not_know_is_safe(string $option, mixed $value): void
    {
        $this->fakeFetches(
            dns: ['files.example' => ['93.184.215.14']],
            responses: ['https://files.example/a' => Http::response('ok')],
        );
        Http::globalOptions([$option => $value]);

        $this->assertBlocked(
            fn () => $this->fetcher()->get('https://files.example/a'),
            "Refusing to fetch a URL while the application's HTTP client options set '{$option}'.",
        );

        $this->assertSame([], $this->fetches);
    }

    public function test_it_refuses_to_fetch_without_certificate_verification(): void
    {
        $this->fakeFetches(
            dns: ['files.example' => ['93.184.215.14']],
            responses: ['https://files.example/a' => Http::response('ok')],
        );
        Http::globalOptions(['verify' => false]);

        $this->assertBlocked(
            fn () => $this->fetcher()->get('https://files.example/a'),
            "Refusing to fetch a URL while the application's HTTP client options turn off certificate verification.",
        );

        $this->assertSame([], $this->fetches);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function inheritableOptions(): array
    {
        return [
            'connection timeout' => ['connect_timeout', 3],
            'read timeout' => ['read_timeout', 30.0],
            'minimum TLS version' => ['crypto_method', STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT],
            'maximum TLS version' => ['crypto_method_max', STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT],
            'exceptions on error statuses' => ['http_errors', true],
            'certificate verification' => ['verify', true],
            'CA bundle' => ['verify', '/etc/ssl/certs/ca-certificates.crt'],
        ];
    }

    #[DataProvider('inheritableOptions')]
    public function test_it_keeps_an_option_that_only_tunes_the_connection(string $option, mixed $value): void
    {
        $this->fakeFetches(
            dns: ['files.example' => ['93.184.215.14']],
            responses: ['https://files.example/a' => Http::response('ok')],
        );
        Http::globalOptions([$option => $value]);

        $this->assertSame('ok', $this->fetcher()->get('https://files.example/a')->body());

        $this->assertSame($value, $this->fetches[0]['options'][$option] ?? null);
    }

    public function test_it_keeps_the_http_version_that_the_application_sets(): void
    {
        $this->fakeFetches(
            dns: ['files.example' => ['93.184.215.14']],
            responses: ['https://files.example/a' => Http::response('ok')],
        );
        Http::globalOptions(['version' => '2.0']);

        $this->fetcher()->get('https://files.example/a');

        $this->assertSame('2.0', $this->fetches[0]['protocol']);
    }

    public function test_it_calls_the_transfer_statistics_callback_from_the_application(): void
    {
        $this->serve();
        $urls = [];
        Http::globalOptions(['on_stats' => static function (TransferStats $stats) use (&$urls): void {
            $urls[] = (string) $stats->getEffectiveUri();
        }]);

        $this->fetcher()->get($this->url('/sized?bytes=5'), timeout: 5);

        $this->assertSame([$this->url('/sized?bytes=5')], $urls);
    }

    public function test_a_host_application_can_fake_a_download_in_its_own_tests(): void
    {
        $this->fakeDns(['files.example' => ['93.184.215.14']]);
        Http::preventStrayRequests();
        Http::fake(['files.example/*' => Http::response('faked bytes')]);

        $this->assertSame('faked bytes', $this->fetcher()->get('https://files.example/a')->body());

        Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://files.example/a');
    }

    /**
     * @return array<string, array{string, mixed, mixed}>
     */
    public static function inheritedOptions(): array
    {
        return [
            'streaming' => ['stream', true, false],
            'redirects' => ['allow_redirects', ['max' => 10], false],
            'decoding off' => ['decode_content', false, true],
            'IP version' => ['force_ip_resolve', 'v6', null],
            'credentials' => ['auth', ['user', 'secret', 'digest'], null],
        ];
    }

    #[DataProvider('inheritedOptions')]
    public function test_it_overrides_an_option_that_the_application_sets(string $option, mixed $inherited, mixed $sent): void
    {
        $this->fakeFetches(
            dns: ['files.example' => ['93.184.215.14']],
            responses: ['https://files.example/a' => Http::response('ok')],
        );
        Http::globalOptions([$option => $inherited]);

        $this->fetcher()->get('https://files.example/a');

        $this->assertSame($sent, $this->fetches[0]['options'][$option] ?? null);
    }

    public function test_it_sends_no_digest_credentials_from_the_application(): void
    {
        $this->fakeFetches(
            dns: ['files.example' => ['93.184.215.14']],
            responses: ['https://files.example/a' => Http::response('ok')],
        );
        Http::globalOptions(['auth' => ['user', 'secret', 'digest']]);

        $this->fetcher()->get('https://files.example/a');

        $this->assertArrayNotHasKey(CURLOPT_USERPWD, $this->fetches[0]['curl']);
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

    public function test_it_sends_other_caller_headers_only_to_the_first_origin(): void
    {
        $this->fakeFetches(
            dns: [
                'files.example' => ['93.184.215.14'],
                'cdn.example' => ['93.184.215.15'],
            ],
            responses: [
                'https://files.example/a' => Http::response('', 302, ['Location' => 'https://cdn.example/b']),
                'https://cdn.example/b' => Http::response('ok'),
            ],
        );

        $this->fetcher()->get('https://files.example/a', [
            'X-Api-Key' => 'secret',
            'Accept' => 'text/plain',
            'Accept-Language' => 'pt-PT',
            'User-Agent' => 'Fetcher/1.0',
        ]);

        $this->assertSame(['secret'], $this->fetches[0]['headers']['X-Api-Key']);
        $this->assertArrayNotHasKey('X-Api-Key', $this->fetches[1]['headers']);
        $this->assertSame(['text/plain'], $this->fetches[1]['headers']['Accept']);
        $this->assertSame(['pt-PT'], $this->fetches[1]['headers']['Accept-Language']);
        $this->assertSame(['Fetcher/1.0'], $this->fetches[1]['headers']['User-Agent']);
    }

    public function test_it_sends_the_host_of_each_redirect_target_instead_of_the_caller_host_header(): void
    {
        $this->fakeFetches(
            dns: [
                'files.example' => ['93.184.215.14'],
                'cdn.example' => ['93.184.215.15'],
            ],
            responses: [
                'https://files.example/a' => Http::response('', 302, ['Location' => 'https://cdn.example/b']),
                'https://cdn.example/b' => Http::response('ok'),
            ],
        );

        $this->fetcher()->get('https://files.example/a', ['Host' => 'files.example']);

        $this->assertSame(['cdn.example'], $this->fetches[1]['headers']['Host']);
    }

    public function test_it_never_sends_other_caller_headers_over_plain_http(): void
    {
        $this->fakeFetches(
            dns: ['files.example' => ['93.184.215.14']],
            responses: ['http://files.example/a' => Http::response('ok')],
        );

        $this->fetcher()->get('http://files.example/a', ['X-Api-Key' => 'secret']);

        $this->assertArrayNotHasKey('X-Api-Key', $this->fetches[0]['headers']);
    }

    public function test_it_sends_headers_from_the_application_only_to_the_first_origin(): void
    {
        $this->fakeFetches(
            dns: [
                'files.example' => ['93.184.215.14'],
                'cdn.example' => ['93.184.215.15'],
            ],
            responses: [
                'https://files.example/a' => Http::response('', 302, ['Location' => 'https://cdn.example/b']),
                'https://cdn.example/b' => Http::response('ok'),
            ],
        );
        Http::globalOptions(['headers' => ['X-Api-Key' => 'secret']]);

        $this->fetcher()->get('https://files.example/a');

        $this->assertSame(['secret'], $this->fetches[0]['headers']['X-Api-Key']);
        $this->assertArrayNotHasKey('X-Api-Key', $this->fetches[1]['headers']);
    }

    public function test_it_sends_authorization_to_an_https_url_with_an_upper_case_scheme(): void
    {
        $this->fakeFetches(
            dns: ['files.example' => ['93.184.215.14']],
            responses: ['https://files.example/a' => Http::response('ok')],
        );

        $this->fetcher()->get('HTTPS://files.example/a', ['Authorization' => 'Bearer secret']);

        $this->assertSame(['Bearer secret'], $this->fetches[0]['headers']['Authorization']);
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

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function hostsThatCurlReadsDifferently(): array
    {
        $notAHost = 'Refusing to fetch a URL whose host is not a hostname or an IP address: ';
        $credentials = 'Refusing to fetch a URL with a user name or password in it.';

        return [
            'percent-encoded dot' => ['http://foo%2ebar.attacker.example/a', 'foo%2ebar.attacker.example', $notAHost.'foo%2ebar.attacker.example'],
            'percent-encoded letter' => ['http://loc%61lhost/a', 'loc%61lhost', $notAHost.'loc%61lhost'],
            'decimal IPv4' => ['http://2130706433/a', '2130706433', $notAHost.'2130706433'],
            'hexadecimal IPv4' => ['http://0x7f.1/a', '0x7f.1', $notAHost.'0x7f.1'],
            'octal IPv4' => ['http://0177.0.0.1/a', '0177.0.0.1', $notAHost.'0177.0.0.1'],
            'shortened IPv4' => ['http://127.1/a', '127.1', $notAHost.'127.1'],
            'IPv6 zone ID' => ['http://[fe80::1%25eth0]/a', '[fe80::1%eth0]', $notAHost.'[fe80::1%eth0]'],
            'invalid punycode' => ['http://xn--a.example/a', 'xn--a.example', $notAHost.'xn--a.example'],
            'user name' => ['http://user@files.example/a', 'files.example', $credentials],
            'backslash before the user name separator' => ['http://evil.example\@files.example/a', 'files.example', $credentials],
        ];
    }

    #[DataProvider('hostsThatCurlReadsDifferently')]
    public function test_it_refuses_a_redirect_to_a_host_that_curl_reads_differently(string $location, string $parsedHost, string $message): void
    {
        $this->fakeFetches(
            dns: [
                'files.example' => ['93.184.215.14'],
                $parsedHost => ['93.184.215.15'],
            ],
            responses: [
                'https://files.example/a' => Http::response('', 302, ['Location' => $location]),
                (string) new Uri($location) => Http::response('internal page'),
            ],
        );

        $this->assertBlocked(fn () => $this->fetcher()->get('https://files.example/a'), $message);

        $this->assertSame(['https://files.example/a'], array_column($this->fetches, 'url'));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function hostsWithACanonicalForm(): array
    {
        return [
            'upper case and a trailing dot' => ['https://FILES.Example./a', 'https://files.example/a', 'files.example'],
            'internationalized' => ['https://bücher.example/a', 'https://xn--bcher-kva.example/a', 'xn--bcher-kva.example'],
        ];
    }

    #[DataProvider('hostsWithACanonicalForm')]
    public function test_it_checks_pins_and_requests_the_canonical_form_of_the_host(string $url, string $requested, string $host): void
    {
        $resolver = $this->fakeFetches(
            dns: [$host => ['93.184.215.14']],
            responses: [$requested => Http::response('ok')],
        );

        $this->fetcher()->get($url);

        $this->assertSame([$host], $resolver->lookups);
        $this->assertSame([$requested], array_column($this->fetches, 'url'));
        $this->assertSame(["{$host}:443:93.184.215.14"], $this->fetches[0]['curl'][CURLOPT_RESOLVE]);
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

    /**
     * @return array<string, array{string}>
     */
    public static function publicLiteralAddresses(): array
    {
        return [
            'IPv4' => ['https://93.184.215.14/a'],
            'IPv6' => ['https://[2606:2800:220:1::]/a'],
        ];
    }

    #[DataProvider('publicLiteralAddresses')]
    public function test_it_fetches_from_a_public_literal_address_without_a_dns_lookup(string $url): void
    {
        $resolver = $this->fakeFetches(dns: [], responses: [$url => Http::response('ok')]);

        $this->assertSame('ok', $this->fetcher()->get($url)->body());

        $this->assertSame([], $resolver->lookups);
        $this->assertSame([CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true], $this->fetches[0]['curl']);
    }

    #[DataProvider('nonGlobalAddresses')]
    public function test_it_refuses_a_literal_address_that_is_not_global(string $ip): void
    {
        $host = str_contains($ip, ':') ? "[{$ip}]" : $ip;
        $resolver = $this->fakeFetches(dns: [], responses: []);

        $this->assertBlocked(fn () => $this->fetcher()->get("https://{$host}/a"));

        $this->assertSame([], $resolver->lookups);
        $this->assertSame([], $this->fetches);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function defaultPorts(): array
    {
        return [
            'https' => ['https://files.example/a', '443'],
            'http' => ['http://files.example/a', '80'],
        ];
    }

    #[DataProvider('defaultPorts')]
    public function test_it_pins_every_address_on_the_default_port_of_the_scheme(string $url, string $port): void
    {
        $this->fakeFetches(
            dns: ['files.example' => ['93.184.215.14', '2606:2800:220:1::']],
            responses: [$url => Http::response('ok')],
        );

        $this->fetcher()->get($url);

        $this->assertSame(
            ["files.example:{$port}:93.184.215.14,[2606:2800:220:1::]"],
            $this->fetches[0]['curl'][CURLOPT_RESOLVE],
        );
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
