<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\Zendesk\Resources;

use Illuminate\Support\Facades\Http;
use Integrations\Adapters\Tests\Support\RecordsFetches;
use Integrations\Adapters\Tests\TestCase;
use Integrations\Adapters\Zendesk\ZendeskClient;
use Integrations\Adapters\Zendesk\ZendeskProvider;
use Integrations\Testing\CreatesIntegration;

class ZendeskAttachmentsTest extends TestCase
{
    use CreatesIntegration;
    use RecordsFetches;

    private const string CONTENT_URL = 'https://acme.zendesk.com/attachments/token/abc/?name=log.txt';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => true]);
    }

    private function createClient(): ZendeskClient
    {
        return new ZendeskClient($this->createIntegration(
            providerKey: 'zendesk',
            providerClass: ZendeskProvider::class,
            credentials: ['email' => 'test@acme.com', 'token' => 'fake-token'],
            metadata: ['subdomain' => 'acme'],
        ));
    }

    public function test_download_refuses_a_redirect_to_a_private_address(): void
    {
        $this->fakeFetches(
            dns: [
                'acme.zendesk.com' => ['216.198.53.6'],
                'internal.example' => ['172.16.4.2'],
            ],
            responses: [
                self::CONTENT_URL => Http::response('', 302, ['Location' => 'https://internal.example/']),
                'https://internal.example/' => Http::response('internal page'),
            ],
        );

        $this->assertBlocked(fn () => $this->createClient()->attachments()->download(self::CONTENT_URL));

        $this->assertSame([self::CONTENT_URL], array_column($this->fetches, 'url'));
    }

    public function test_download_follows_a_redirect_to_a_public_address(): void
    {
        $cdnUrl = 'https://zdusercontent.example/log.txt';

        $this->fakeFetches(
            dns: [
                'acme.zendesk.com' => ['216.198.53.6'],
                'zdusercontent.example' => ['104.16.51.111'],
            ],
            responses: [
                self::CONTENT_URL => Http::response('', 302, ['Location' => $cdnUrl]),
                $cdnUrl => Http::response('log contents'),
            ],
        );

        $this->assertSame('log contents', $this->createClient()->attachments()->download(self::CONTENT_URL));

        $this->assertSame(['zdusercontent.example:443:104.16.51.111'], $this->fetches[1]['curl'][CURLOPT_RESOLVE]);
    }
}
