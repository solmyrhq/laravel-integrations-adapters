<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\Postmark;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Integrations\Adapters\Postmark\PostmarkClient;
use Integrations\Adapters\Postmark\PostmarkProvider;
use Integrations\Adapters\Tests\TestCase;
use Integrations\Models\IntegrationRequest;
use Integrations\Testing\CreatesIntegration;
use Postmark\PostmarkClient as PostmarkSdkClient;

class PostmarkResourcesTest extends TestCase
{
    use CreatesIntegration;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => true]);
    }

    public function test_dump_returns_the_raw_source_of_a_bounce(): void
    {
        $client = $this->createClient(new Response(200, [], (string) json_encode(['Body' => 'Received: from mx.example'])));

        $this->assertSame('Received: from mx.example', $client->bounces()->dump(12345));
    }

    public function test_dump_returns_an_empty_string_when_postmark_no_longer_has_the_source(): void
    {
        $client = $this->createClient(new Response(200, [], (string) json_encode(['Body' => null])));

        $this->assertSame('', $client->bounces()->dump(12345));
    }

    public function test_listing_webhook_endpoints_filters_by_message_stream(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.postmarkapp.com/webhooks*' => Http::response(['Webhooks' => [$this->fakeEndpoint()]])]);

        $response = $this->createClient()->webhookEndpoints()->list('broadcasts');

        $this->assertSame(7, $response?->Webhooks->first()?->ID);
        Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://api.postmarkapp.com/webhooks?MessageStream=broadcasts');
        $this->assertSame('webhooks?MessageStream=broadcasts', IntegrationRequest::query()->sole()->endpoint);
    }

    public function test_listing_webhook_endpoints_without_a_message_stream_sends_no_filter(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.postmarkapp.com/webhooks' => Http::response(['Webhooks' => [$this->fakeEndpoint()]])]);

        $response = $this->createClient()->webhookEndpoints()->list();

        $this->assertSame(7, $response?->Webhooks->first()?->ID);
        Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://api.postmarkapp.com/webhooks');
        $this->assertSame('webhooks', IntegrationRequest::query()->sole()->endpoint);
    }

    public function test_creating_a_webhook_endpoint_returns_the_endpoint(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.postmarkapp.com/webhooks' => Http::response($this->fakeEndpoint())]);

        $endpoint = $this->createClient()->webhookEndpoints()->create('https://app.example/hooks');

        $this->assertSame(7, $endpoint?->ID);
    }

    private function createClient(Response ...$responses): PostmarkClient
    {
        $integration = $this->createIntegration(
            providerKey: 'postmark',
            providerClass: PostmarkProvider::class,
            credentials: ['server_token' => 'srv-abc'],
        );

        $sdk = new PostmarkSdkClient('srv-abc');
        $sdk->setClient(new GuzzleClient(['handler' => HandlerStack::create(new MockHandler($responses))]));

        return new PostmarkClient($integration, $sdk);
    }

    /**
     * @return array<string, mixed>
     */
    private function fakeEndpoint(): array
    {
        return [
            'ID' => 7,
            'Url' => 'https://app.example/hooks',
            'MessageStream' => 'broadcasts',
        ];
    }
}
