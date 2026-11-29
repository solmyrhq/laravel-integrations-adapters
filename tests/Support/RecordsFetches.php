<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Support;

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
    /** @var list<array{url: string, headers: array<string, list<string>>, curl: array<int, mixed>, allow_redirects: mixed}> */
    private array $fetches = [];

    /**
     * @param  array<string, list<string>>  $dns
     * @param  array<string, PromiseInterface>  $responses  Keyed by exact URL, not by Http::fake() pattern.
     */
    private function fakeFetches(array $dns, array $responses): FakeHostResolver
    {
        $resolver = new FakeHostResolver($dns);
        $this->app->instance(HostResolver::class, $resolver);

        Http::fake(function (Request $request, array $options) use ($responses): PromiseInterface {
            $curl = $options['curl'] ?? [];
            $this->fetches[] = [
                'url' => $request->url(),
                'headers' => $request->headers(),
                'curl' => is_array($curl) ? $curl : [],
                'allow_redirects' => $options['allow_redirects'] ?? null,
            ];

            return $responses[$request->url()] ?? throw new RuntimeException("Unexpected request to {$request->url()}");
        });

        return $resolver;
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
