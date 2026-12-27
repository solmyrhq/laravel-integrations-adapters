<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\GitHub;

use Github\AuthMethod;
use Github\Client as GithubSdkClient;
use Github\HttpClient\Builder;
use GuzzleHttp\Psr7\Response;
use Http\Mock\Client as MockHttpClient;
use Integrations\Adapters\GitHub\GitHubClient;
use Integrations\Adapters\GitHub\GitHubProvider;
use Integrations\Adapters\GitHub\GitHubResource;
use Integrations\Adapters\Tests\TestCase;
use Integrations\RequestContext;
use Integrations\Testing\CreatesIntegration;

class GitHubResourceTest extends TestCase
{
    use CreatesIntegration;

    public function test_it_reports_the_request_id_and_the_rate_limit(): void
    {
        $ctx = $this->reportAfterResponse([
            'X-GitHub-Request-Id' => 'ABCD:1234',
            'X-RateLimit-Remaining' => '0',
            'X-RateLimit-Reset' => '1767225600',
        ]);

        $this->assertSame('ABCD:1234', $ctx->providerRequestId());
        $this->assertSame(0, $ctx->rateLimitRemaining());
        $this->assertSame(1767225600, $ctx->rateLimitResetAt()?->getTimestamp());
    }

    public function test_it_reports_nothing_for_missing_headers(): void
    {
        $ctx = $this->reportAfterResponse([]);

        $this->assertNull($ctx->providerRequestId());
        $this->assertNull($ctx->rateLimitRemaining());
        $this->assertNull($ctx->rateLimitResetAt());
    }

    public function test_it_ignores_rate_limit_headers_that_are_not_numbers(): void
    {
        $ctx = $this->reportAfterResponse([
            'X-RateLimit-Remaining' => 'unlimited',
            'X-RateLimit-Reset' => 'never',
        ]);

        $this->assertNull($ctx->rateLimitRemaining());
        $this->assertNull($ctx->rateLimitResetAt());
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function reportAfterResponse(array $headers): RequestContext
    {
        $integration = $this->createIntegration(
            providerKey: 'github',
            providerClass: GitHubProvider::class,
            credentials: ['token' => 'ghp_fake123'],
            metadata: ['owner' => 'acme', 'repo' => 'widgets'],
        );

        $mockHttp = new MockHttpClient;
        $mockHttp->addResponse(new Response(200, $headers, '{}'));

        $sdk = new GithubSdkClient(new Builder($mockHttp));
        $sdk->authenticate('ghp_fake123', null, AuthMethod::ACCESS_TOKEN);
        $sdk->getHttpClient()->get('/user');

        $ctx = new RequestContext;
        (new TestableGitHubResource($integration, new GitHubClient($integration, $sdk)))->reportForTest($ctx);

        return $ctx;
    }
}

class TestableGitHubResource extends GitHubResource
{
    public function reportForTest(RequestContext $ctx): void
    {
        $this->reportGitHubMetadata($ctx);
    }
}
