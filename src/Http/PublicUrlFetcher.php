<?php

declare(strict_types=1);

namespace Integrations\Adapters\Http;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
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
 */
class PublicUrlFetcher
{
    public const int MAX_REDIRECTS = 5;

    public const int DEFAULT_MAX_BYTES = 52_428_800;

    private const array REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    public function __construct(private readonly HostResolver $resolver) {}

    /**
     * @param  array<string, string>  $headers  Authorization is sent only over HTTPS, and only to the origin of $url.
     */
    public function get(string $url, array $headers = [], int $timeout = 120): Response
    {
        $origin = self::parse($url);
        $uri = $origin;
        $maxBytes = self::maxBytes();

        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++) {
            $response = $this->send($uri, self::mayAuthorize($uri, $origin) ? $headers : self::withoutAuthorization($headers), $timeout, $maxBytes);

            if (! in_array($response->status(), self::REDIRECT_STATUSES, true)) {
                return $response->throw();
            }

            $location = $response->header('Location');
            if ($location === '') {
                throw new RuntimeException("Redirect from {$uri} has no Location header.");
            }

            $uri = self::parse((string) UriResolver::resolve($uri, new Uri($location)));
        }

        throw new RuntimeException('Stopped after '.self::MAX_REDIRECTS." redirects from {$url}.");
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function send(UriInterface $uri, array $headers, int $timeout, int $maxBytes): Response
    {
        try {
            return Http::timeout($timeout)
                ->withHeaders($headers)
                ->withOptions([
                    'allow_redirects' => false,
                    'proxy' => '',
                    'decode_content' => true,
                    'curl' => $this->pinnedConnection($uri),
                    'sink' => new BoundedSink($maxBytes, (string) $uri),
                    'on_headers' => static fn (ResponseInterface $response) => self::assertDeclaredLength($response, $uri, $maxBytes),
                ])
                ->get((string) $uri);
        } catch (Throwable $e) {
            throw self::findTooLarge($e) ?? $e;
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
        $addresses = $literal !== null ? [$literal] : $this->resolver->resolve($host);
        self::assertPublic($host, $addresses);

        if ($literal === null) {
            $port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);
            $pinned = array_map(static fn (string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip, $addresses);
            $curl[CURLOPT_RESOLVE] = ["{$host}:{$port}:".implode(',', $pinned)];
        }

        return $curl;
    }

    private static function maxBytes(): int
    {
        $value = config('integrations.adapters.max_download_bytes');

        return is_int($value) && $value >= 1 ? $value : self::DEFAULT_MAX_BYTES;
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

    private static function parse(string $url): UriInterface
    {
        $uri = new Uri($url);

        if (! in_array($uri->getScheme(), ['http', 'https'], true)) {
            throw new RuntimeException("Refusing to fetch a URL with the scheme '{$uri->getScheme()}'.");
        }

        if ($uri->getHost() === '') {
            throw new RuntimeException('Cannot parse host from URL.');
        }

        return $uri;
    }

    private static function literalIp(string $host): ?string
    {
        $ip = filter_var(trim($host, '[]'), FILTER_VALIDATE_IP);

        return is_string($ip) ? $ip : null;
    }

    private static function mayAuthorize(UriInterface $uri, UriInterface $origin): bool
    {
        return $uri->getScheme() === 'https'
            && $uri->getScheme() === $origin->getScheme()
            && $uri->getHost() === $origin->getHost()
            && $uri->getPort() === $origin->getPort();
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private static function withoutAuthorization(array $headers): array
    {
        return array_filter(
            $headers,
            static fn (string $name): bool => strcasecmp($name, 'Authorization') !== 0,
            ARRAY_FILTER_USE_KEY,
        );
    }
}
