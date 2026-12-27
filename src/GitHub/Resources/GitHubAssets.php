<?php

declare(strict_types=1);

namespace Integrations\Adapters\GitHub\Resources;

use Integrations\Adapters\GitHub\GitHubResource;
use Integrations\Adapters\Http\CanonicalUrl;
use Integrations\Adapters\Http\PublicUrlFetcher;
use Integrations\RequestContext;
use Psr\Http\Message\UriInterface;

class GitHubAssets extends GitHubResource
{
    public function download(string $url): ?string
    {
        return $this->executeWithErrorHandling(function () use ($url): ?string {
            $result = $this->integration
                ->at($url)
                ->get(function (RequestContext $ctx) use ($url): string {
                    $uri = CanonicalUrl::parse($url);
                    $headers = [];
                    if (self::isGitHubOverHttps($uri)) {
                        $headers = [
                            'Accept' => 'application/octet-stream',
                            'Authorization' => 'Bearer '.$this->token(),
                            'X-GitHub-Api-Version' => '2022-11-28',
                        ];
                    }

                    $response = app(PublicUrlFetcher::class)->get((string) $uri, $headers);

                    $requestId = $response->header('X-GitHub-Request-Id');
                    if ($requestId !== '') {
                        $ctx->reportResponseMetadata(providerRequestId: $requestId);
                    }

                    return $response->body();
                });

            if (! is_string($result)) {
                return null;
            }

            return $result;
        });
    }

    private static function isGitHubOverHttps(UriInterface $uri): bool
    {
        if ($uri->getScheme() !== 'https') {
            return false;
        }

        $domain = $uri->getHost();

        return $domain === 'github.com'
            || str_ends_with($domain, '.github.com')
            || $domain === 'githubusercontent.com'
            || str_ends_with($domain, '.githubusercontent.com');
    }
}
