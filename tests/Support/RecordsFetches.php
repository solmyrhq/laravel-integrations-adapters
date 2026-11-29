<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Support;

use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Integrations\Adapters\Http\HostResolver;
use RuntimeException;

/**
 * Fakes DNS and HTTP for PublicUrlFetcher, and records the URL, headers and
 * Guzzle options of each request in $fetches.
 */
trait RecordsFetches
{
    /** @var list<array{url: string, headers: array<string, list<string>>, curl: array<int, mixed>, allow_redirects: mixed, proxy: mixed}> */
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
     * Sends each request through Guzzle's real cURL handler, with the
     * fetcher's CURLOPT_RESOLVE pin pointed at $server on 127.0.0.1.
     *
     * @param  array<string, list<string>>  $dns
     */
    private function sendFetchesTo(LocalHttpServer $server, array $dns): FakeHostResolver
    {
        $resolver = $this->fakeDns($dns);

        Http::fake(function (Request $request, array $options) use ($server): PromiseInterface {
            $this->recordFetch($request, $options);

            $host = $request->toPsrRequest()->getUri()->getHost();
            $curl = is_array($options['curl'] ?? null) ? $options['curl'] : [];
            if (! array_key_exists(CURLOPT_RESOLVE, $curl)) {
                throw new RuntimeException("The fetcher did not pin {$host}.");
            }

            $curl[CURLOPT_RESOLVE] = ["{$host}:{$server->port}:127.0.0.1"];
            $options['curl'] = $curl;

            return (new CurlHandler)($request->toPsrRequest(), $options);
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
            'headers' => $request->headers(),
            'curl' => is_array($curl) ? $curl : [],
            'allow_redirects' => $options['allow_redirects'] ?? null,
            'proxy' => $options['proxy'] ?? null,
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
