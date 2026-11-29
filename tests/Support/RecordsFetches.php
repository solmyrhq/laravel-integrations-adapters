<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Integrations\Adapters\Http\HostResolver;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * Fakes DNS and HTTP for PublicUrlFetcher, and records the URL, headers and
 * Guzzle options of each request in $fetches.
 */
trait RecordsFetches
{
    /** @var list<array{url: string, protocol: string, headers: array<string, list<string>>, curl: array<int, mixed>, allow_redirects: mixed, proxy: mixed, options: array<string, mixed>}> */
    private array $fetches = [];

    /**
     * @param  array<string, list<string>>  $dns
     * @param  array<string, PromiseInterface>  $responses  Keyed by exact URL, not by Http::fake() pattern.
     */
    private function fakeFetches(array $dns, array $responses): FakeHostResolver
    {
        $resolver = $this->fakeDns($dns);

        Http::fake(function (Request $request, array $options) use ($responses): PromiseInterface {
            $this->recordFetch($request, $options);

            return $responses[$request->url()] ?? throw new RuntimeException("Unexpected request to {$request->url()}");
        });

        return $resolver;
    }

    /**
     * Fakes DNS with $dns and repoints the fetcher's CURLOPT_RESOLVE pin at
     * $server on 127.0.0.1. Records each request in $fetches with its headers
     * from before the fetcher dropped any.
     *
     * @param  array<string, list<string>>  $dns
     */
    private function sendFetchesTo(LocalHttpServer $server, array $dns): FakeHostResolver
    {
        $resolver = $this->fakeDns($dns);

        Http::globalMiddleware(fn (callable $handler): callable => function (RequestInterface $request, array $options) use ($handler, $server): PromiseInterface {
            $this->recordFetch(new Request($request), $options);

            $host = $request->getUri()->getHost();
            $curl = is_array($options['curl'] ?? null) ? $options['curl'] : [];
            $pin = $curl[CURLOPT_RESOLVE] ?? null;
            if (! is_array($pin) || count($pin) !== 1 || ! str_starts_with((string) $pin[0], "{$host}:{$server->port}:")) {
                throw new RuntimeException("The fetcher did not pin {$host}:{$server->port}.");
            }

            $curl[CURLOPT_RESOLVE] = ["{$host}:{$server->port}:127.0.0.1"];
            $options['curl'] = $curl;

            return $handler($request, $options);
        });

        return $resolver;
    }

    /**
     * @param  array<string, list<string>>  $dns
     */
    private function fakeDns(array $dns): FakeHostResolver
    {
        $resolver = new FakeHostResolver($dns);
        $this->app->instance(HostResolver::class, $resolver);

        return $resolver;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function recordFetch(Request $request, array $options): void
    {
        $curl = $options['curl'] ?? [];
        $this->fetches[] = [
            'url' => $request->url(),
            'protocol' => $request->toPsrRequest()->getProtocolVersion(),
            'headers' => $request->headers(),
            'curl' => is_array($curl) ? $curl : [],
            'allow_redirects' => $options['allow_redirects'] ?? null,
            'proxy' => $options['proxy'] ?? null,
            'options' => $options,
        ];
    }

    private function assertBlocked(callable $fetch, string $message = 'URL host resolves to a blocked IP range.'): void
    {
        try {
            $fetch();
        } catch (RuntimeException $e) {
            $this->assertSame($message, $e->getMessage());

            return;
        }

        $this->fail('The fetch was not refused.');
    }
}
