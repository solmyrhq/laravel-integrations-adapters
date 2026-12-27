<?php

declare(strict_types=1);

namespace Integrations\Adapters\Http;

use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use RuntimeException;
use Throwable;

/**
 * Fetches a URL that a third party chose, such as an attachment link in an
 * issue. Throws rather than connect to an address that is not global, on the
 * first request and on each redirect. Throws DownloadTooLarge once the decoded
 * body is larger than config('integrations.adapters.max_download_bytes'), or
 * than DEFAULT_MAX_BYTES when that is not a positive integer.
 *
 * Throws if the application's HTTP client options turn off certificate
 * verification, or set an option, such as 'handler' or 'curl', that is not in
 * INHERITED_OPTIONS and that the fetcher does not replace with its own value.
 */
class PublicUrlFetcher
{
    public const int MAX_REDIRECTS = 5;

    public const int DEFAULT_MAX_BYTES = 52_428_800;

    private const array REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    private const array SAFE_HEADERS = ['accept', 'accept-encoding', 'accept-language', 'user-agent'];

    private const array INHERITED_OPTIONS = [
        'connect_timeout',
        'crypto_method',
        'crypto_method_max',
        'headers',
        'http_errors',
        'on_stats',
        'read_timeout',
        'verify',
        'version',
    ];

    public function __construct(private readonly HostResolver $resolver) {}

    /**
     * @param  array<string, string>  $headers  Sent only over HTTPS to the
     *                                          origin of $url, as are the
     *                                          application's default headers,
     *                                          except Accept, Accept-Encoding,
     *                                          Accept-Language and User-Agent.
     */
    public function get(string $url, array $headers = [], int $timeout = 120): Response
    {
        $origin = CanonicalUrl::parse($url);
        $uri = $origin;
        $maxBytes = self::maxBytes();

        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++) {
            $response = $this->send($uri, self::isOriginOverHttps($uri, $origin), $headers, $timeout, $maxBytes);

            if (! in_array($response->status(), self::REDIRECT_STATUSES, true)) {
                return $response->throw();
            }

            $location = $response->header('Location');
            if ($location === '') {
                throw new RuntimeException("Redirect from {$uri} has no Location header.");
            }

            $uri = CanonicalUrl::parse((string) UriResolver::resolve($uri, new Uri($location)));
        }

        throw new RuntimeException('Stopped after '.self::MAX_REDIRECTS." redirects from {$url}.");
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function send(UriInterface $uri, bool $toOrigin, array $headers, int $timeout, int $maxBytes): Response
    {
        $forced = [
            'timeout' => $timeout,
            'allow_redirects' => false,
            'stream' => false,
            'proxy' => '',
            'decode_content' => true,
            'force_ip_resolve' => null,
            'idn_conversion' => false,
            'auth' => null,
            'curl' => $this->pinnedConnection($uri),
            'sink' => new BoundedSink($maxBytes, (string) $uri),
            'on_headers' => static fn (ResponseInterface $response) => self::assertDeclaredLength($response, $uri, $maxBytes),
        ];

        $request = Http::setHandler(new CurlHandler)->withHeaders($headers)->withOptions($forced);
        self::assertOnlySafeOptions($request->getOptions(), $forced);

        if (! $toOrigin) {
            $request->withRequestMiddleware(self::withSafeHeadersOnly(...));
        }

        try {
            return $request->get((string) $uri);
        } catch (Throwable $e) {
            throw self::findTooLarge($e) ?? $e;
        }
    }

    /**
     * @param  array<array-key, mixed>  $options
     * @param  array<string, mixed>  $forced
     */
    private static function assertOnlySafeOptions(array $options, array $forced): void
    {
        foreach ($options as $key => $value) {
            $isForced = array_key_exists($key, $forced) && $value === $forced[$key];

            if (! $isForced && ! in_array($key, self::INHERITED_OPTIONS, true)) {
                throw new RuntimeException("Refusing to fetch a URL while the application's HTTP client options set '{$key}'.");
            }
        }

        if (($options['verify'] ?? true) === false) {
            throw new RuntimeException("Refusing to fetch a URL while the application's HTTP client options turn off certificate verification.");
        }
    }

    /**
     * @return array<int, mixed>
     */
    private function pinnedConnection(UriInterface $uri): array
    {
        $curl = [
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_FORBID_REUSE => true,
        ];

        $host = $uri->getHost();
        $literal = self::literalIp($host);

        if ($literal === null) {
            $addresses = $this->resolver->resolve($host);
        } else {
            $addresses = [$literal];
        }

        self::assertPublic($host, $addresses);

        if ($literal === null) {
            $port = $uri->getPort() ?? self::defaultPort($uri);
            $pinned = array_map(self::bracketIpv6(...), $addresses);
            $curl[CURLOPT_RESOLVE] = ["{$host}:{$port}:".implode(',', $pinned)];
        }

        return $curl;
    }

    private static function defaultPort(UriInterface $uri): int
    {
        return match ($uri->getScheme()) {
            'https' => 443,
            default => 80,
        };
    }

    private static function bracketIpv6(string $ip): string
    {
        if (str_contains($ip, ':')) {
            return "[{$ip}]";
        }

        return $ip;
    }

    private static function maxBytes(): int
    {
        $value = config('integrations.adapters.max_download_bytes');

        if (is_int($value) && $value >= 1) {
            return $value;
        }

        return self::DEFAULT_MAX_BYTES;
    }

    private static function assertDeclaredLength(ResponseInterface $response, UriInterface $uri, int $maxBytes): void
    {
        $declared = $response->getHeaderLine('Content-Length');

        if (ctype_digit($declared) && (int) $declared > $maxBytes) {
            throw new DownloadTooLarge("Response from {$uri} declares {$declared} bytes, more than the download limit of {$maxBytes}.");
        }
    }

    private static function findTooLarge(Throwable $e): ?DownloadTooLarge
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof DownloadTooLarge) {
                return $cause;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $addresses
     */
    private static function assertPublic(string $host, array $addresses): void
    {
        if ($addresses === []) {
            throw new RuntimeException("Cannot resolve hostname: {$host}");
        }

        foreach ($addresses as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
                throw new RuntimeException('URL host resolves to a blocked IP range.');
            }
        }
    }

    private static function literalIp(string $host): ?string
    {
        $ip = filter_var(trim($host, '[]'), FILTER_VALIDATE_IP);

        if (! is_string($ip)) {
            return null;
        }

        return $ip;
    }

    private static function isOriginOverHttps(UriInterface $uri, UriInterface $origin): bool
    {
        return $uri->getScheme() === 'https'
            && $uri->getScheme() === $origin->getScheme()
            && $uri->getHost() === $origin->getHost()
            && $uri->getPort() === $origin->getPort();
    }

    private static function withSafeHeadersOnly(RequestInterface $request): RequestInterface
    {
        foreach (array_keys($request->getHeaders()) as $name) {
            if (! in_array(mb_strtolower((string) $name), self::SAFE_HEADERS, true)) {
                $request = $request->withoutHeader((string) $name);
            }
        }

        return $request->withHeader('Host', $request->getUri()->getAuthority());
    }
}
