<?php

declare(strict_types=1);

namespace Integrations\Adapters\Http;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\UriInterface;
use RuntimeException;

/**
 * Fetches a URL that a third party chose, such as an attachment link in an
 * issue. Refuses to connect to an address that is not global, including on
 * each redirect that it follows.
 */
class PublicUrlFetcher
{
    public const int MAX_REDIRECTS = 5;

    private const array REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    public function __construct(private readonly HostResolver $resolver) {}

    /**
     * @param  array<string, string>  $headers  Authorization goes only to the origin of $url, not to a redirect to another origin.
     */
    public function get(string $url, array $headers = [], int $timeout = 120): Response
    {
        $origin = self::parse($url);
        $uri = $origin;

        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++) {
            $response = $this->send($uri, self::sameOrigin($uri, $origin) ? $headers : self::withoutAuthorization($headers), $timeout);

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
    private function send(UriInterface $uri, array $headers, int $timeout): Response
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

        return Http::timeout($timeout)
            ->withHeaders($headers)
            ->withOptions(['allow_redirects' => false, 'curl' => $curl])
            ->get((string) $uri);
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

    private static function sameOrigin(UriInterface $a, UriInterface $b): bool
    {
        return $a->getScheme() === $b->getScheme()
            && $a->getHost() === $b->getHost()
            && $a->getPort() === $b->getPort();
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
