<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\GitHub\Resources;

use Illuminate\Support\Facades\Http;
use Integrations\Adapters\GitHub\GitHubClient;
use Integrations\Adapters\GitHub\GitHubProvider;
use Integrations\Adapters\Tests\Support\RecordsFetches;
use Integrations\Adapters\Tests\TestCase;
use Integrations\Testing\CreatesIntegration;

class GitHubAssetsTest extends TestCase
{
    use CreatesIntegration;
    use RecordsFetches;

    private const string ASSET_URL = 'https://api.github.com/repos/acme/widgets/releases/assets/7';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => true]);
    }

    private function createClient(): GitHubClient
    {
        $integration = $this->createIntegration(
            providerKey: 'github',
            providerClass: GitHubProvider::class,
            credentials: ['token' => 'ghp_fake123'],
            metadata: ['owner' => 'acme', 'repo' => 'widgets'],
        );

        return new GitHubClient($integration);
    }

    public function test_download_refuses_a_redirect_to_a_literal_private_address(): void
    {
        $this->fakeFetches(
            dns: ['api.github.com' => ['140.82.112.6']],
            responses: [
                self::ASSET_URL => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
                'http://169.254.169.254/latest/meta-data/' => Http::response('instance credentials'),
            ],
        );

        $this->assertBlocked(fn () => $this->createClient()->assets()->download(self::ASSET_URL));

        $this->assertSame([self::ASSET_URL], array_column($this->fetches, 'url'));
    }

    public function test_download_refuses_a_redirect_to_a_name_that_resolves_to_a_private_address(): void
    {
        $this->fakeFetches(
            dns: [
                'api.github.com' => ['140.82.112.6'],
                'internal.example' => ['10.0.0.5'],
            ],
            responses: [
                self::ASSET_URL => Http::response('', 302, ['Location' => 'https://internal.example/admin']),
                'https://internal.example/admin' => Http::response('internal page'),
            ],
        );

        $this->assertBlocked(fn () => $this->createClient()->assets()->download(self::ASSET_URL));

        $this->assertSame([self::ASSET_URL], array_column($this->fetches, 'url'));
    }

    public function test_download_refuses_a_name_with_both_public_and_private_addresses(): void
    {
        $resolver = $this->fakeFetches(
            dns: ['assets.example' => ['140.82.112.3', '127.0.0.1']],
            responses: ['https://assets.example/file.zip' => Http::response('bytes')],
        );

        $this->assertBlocked(fn () => $this->createClient()->assets()->download('https://assets.example/file.zip'));

        $this->assertSame(['assets.example'], $resolver->lookups);
        $this->assertSame([], $this->fetches);
    }

    public function test_download_follows_a_redirect_to_a_public_address_and_pins_each_connection(): void
    {
        $signedUrl = 'https://objects.githubusercontent.com/release-asset/7?X-Amz-Signature=abc';

        $this->fakeFetches(
            dns: [
                'api.github.com' => ['140.82.112.6'],
                'objects.githubusercontent.com' => ['185.199.108.133', '2606:50c0:8000::154'],
            ],
            responses: [
                self::ASSET_URL => Http::response('', 302, ['Location' => $signedUrl]),
                $signedUrl => Http::response('release bytes', 200, ['X-GitHub-Request-Id' => 'ABCD:1234']),
            ],
        );

        $body = $this->createClient()->assets()->download(self::ASSET_URL);

        $this->assertSame('release bytes', $body);
        $this->assertSame([self::ASSET_URL, $signedUrl], array_column($this->fetches, 'url'));
        $this->assertSame(['api.github.com:443:140.82.112.6'], $this->fetches[0]['curl'][CURLOPT_RESOLVE]);
        $this->assertSame(
            ['objects.githubusercontent.com:443:185.199.108.133,[2606:50c0:8000::154]'],
            $this->fetches[1]['curl'][CURLOPT_RESOLVE],
        );
        $this->assertFalse($this->fetches[0]['allow_redirects']);
    }

    public function test_download_sends_the_token_only_to_the_origin_of_the_asset_url(): void
    {
        $signedUrl = 'https://objects.githubusercontent.com/release-asset/7';

        $this->fakeFetches(
            dns: [
                'api.github.com' => ['140.82.112.6'],
                'objects.githubusercontent.com' => ['185.199.108.133'],
            ],
            responses: [
                self::ASSET_URL => Http::response('', 302, ['Location' => $signedUrl]),
                $signedUrl => Http::response('release bytes'),
            ],
        );

        $this->createClient()->assets()->download(self::ASSET_URL);

        $this->assertSame(['Bearer ghp_fake123'], $this->fetches[0]['headers']['Authorization']);
        $this->assertArrayNotHasKey('Authorization', $this->fetches[1]['headers']);
        $this->assertSame(['application/octet-stream'], $this->fetches[1]['headers']['Accept']);
    }

    public function test_download_sends_the_token_to_a_github_url_with_an_upper_case_scheme_and_host(): void
    {
        $this->fakeFetches(
            dns: ['api.github.com' => ['140.82.112.6']],
            responses: [self::ASSET_URL => Http::response('release bytes')],
        );

        $this->createClient()->assets()->download('HTTPS://API.GitHub.com/repos/acme/widgets/releases/assets/7');

        $this->assertSame(['Bearer ghp_fake123'], $this->fetches[0]['headers']['Authorization']);
    }

    public function test_download_sends_the_token_to_a_github_url_whose_host_ends_in_a_dot(): void
    {
        $this->fakeFetches(
            dns: ['api.github.com' => ['140.82.112.6']],
            responses: [self::ASSET_URL => Http::response('release bytes')],
        );

        $this->createClient()->assets()->download('https://api.github.com./repos/acme/widgets/releases/assets/7');

        $this->assertSame([self::ASSET_URL], array_column($this->fetches, 'url'));
        $this->assertSame(['Bearer ghp_fake123'], $this->fetches[0]['headers']['Authorization']);
    }

    public function test_download_sends_no_token_to_a_plain_http_github_url(): void
    {
        $url = 'http://github.com/user-attachments/assets/0f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0';

        $this->fakeFetches(
            dns: ['github.com' => ['140.82.112.3']],
            responses: [$url => Http::response('attachment bytes')],
        );

        $this->assertSame('attachment bytes', $this->createClient()->assets()->download($url));

        $this->assertArrayNotHasKey('Authorization', $this->fetches[0]['headers']);
    }

    public function test_download_sends_no_token_to_a_host_outside_github(): void
    {
        $this->fakeFetches(
            dns: ['assets.example' => ['93.184.215.14']],
            responses: ['https://assets.example/file.zip' => Http::response('bytes')],
        );

        $this->assertSame('bytes', $this->createClient()->assets()->download('https://assets.example/file.zip'));

        $this->assertArrayNotHasKey('Authorization', $this->fetches[0]['headers']);
    }
}
