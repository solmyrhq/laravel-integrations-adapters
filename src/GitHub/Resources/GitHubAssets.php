<?php

declare(strict_types=1);

namespace Integrations\Adapters\GitHub\Resources;

use Integrations\Adapters\GitHub\GitHubResource;
use Integrations\Adapters\Http\PublicUrlFetcher;
use Integrations\RequestContext;

use function Safe\parse_url;

class GitHubAssets extends GitHubResource
{
    public function download(string $url): ?string
    {
        return $this->executeWithErrorHandling(function () use ($url): ?string {
            $headers = self::isGitHubOverHttps($url) ? [
                'Accept' => 'application/octet-stream',
                'Authorization' => 'Bearer '.$this->token(),
                'X-GitHub-Api-Version' => '2022-11-28',
            ] : [];

            $result = $this->integration
                ->at($url)
                ->get(function (RequestContext $ctx) use ($url, $headers): string {
                    $response = app(PublicUrlFetcher::class)->get($url, $headers);

                    $requestId = $response->header('X-GitHub-Request-Id');
                    if ($requestId !== '') {
                        $ctx->reportResponseMetadata(providerRequestId: $requestId);
                    }

                    return $response->body();
                });

            return is_string($result) ? $result : null;
        });
    }

    private static function isGitHubOverHttps(string $url): bool
    {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https') {
            return false;
        }

        $domain = $parts['host'] ?? '';

        return $domain === 'github.com'
            || str_ends_with($domain, '.github.com')
            || $domain === 'githubusercontent.com'
            || str_ends_with($domain, '.githubusercontent.com');
    }
}
