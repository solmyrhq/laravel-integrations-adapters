<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\Postmark;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Integrations\Adapters\Postmark\PostmarkClient;
use Integrations\Adapters\Postmark\PostmarkProvider;
use Integrations\Adapters\Tests\TestCase;
use Integrations\Exceptions\IdempotencyConflict;
use Integrations\Exceptions\SchemaDriftException;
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

    public function test_a_created_webhook_endpoint_is_returned_when_the_response_does_not_hydrate(): void
    {
        Exceptions::fake();
        Http::preventStrayRequests();
        Http::fake(['https://api.postmarkapp.com/webhooks' => Http::response(['ID' => 7, 'Url' => null, 'HttpHeaders' => 'none'])]);

        $triggers = ['Open' => ['Enabled' => true]];
        $endpoints = $this->createClient()->webhookEndpoints();
        $endpoint = $endpoints->create('https://app.example/hooks', 'broadcasts', triggers: $triggers, idempotencyKey: 'hook:1');

        $this->assertSame(7, $endpoint?->ID);
        $this->assertSame('https://app.example/hooks', $endpoint->Url);
        $this->assertSame('broadcasts', $endpoint->MessageStream);
        $this->assertSame($triggers, $endpoint->Triggers);
        $this->assertNull($endpoint->HttpHeaders);
        $this->assertSame('none', $endpoint->original['HttpHeaders'] ?? null);
        Exceptions::assertReported(SchemaDriftException::class);
        Exceptions::assertReportedCount(1);

        $this->expectException(IdempotencyConflict::class);
        $endpoints->create('https://app.example/hooks', 'broadcasts', idempotencyKey: 'hook:1');
    }

    public function test_a_created_webhook_endpoint_that_the_response_does_not_identify_keeps_its_idempotency_key(): void
    {
        Log::spy();
        Http::preventStrayRequests();
        Http::fake(['https://api.postmarkapp.com/webhooks' => Http::response('')]);

        $endpoints = $this->createClient()->webhookEndpoints();

        $this->assertNull($endpoints->create('https://app.example/hooks', 'broadcasts', idempotencyKey: 'hook:1'));
        Log::shouldHaveReceived('warning')->withArgs(
            static fn (string $message, array $context = []): bool => str_contains($message, 'does not identify') && $context === ['message_stream' => 'broadcasts'],
        );

        $this->expectException(IdempotencyConflict::class);
        $endpoints->create('https://app.example/hooks', idempotencyKey: 'hook:1');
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
