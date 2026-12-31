<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\Stripe;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Integrations\Adapters\Stripe\Events\StripeWebhookReceived;
use Integrations\Adapters\Stripe\StripeCredentials;
use Integrations\Adapters\Stripe\StripeMetadata;
use Integrations\Adapters\Stripe\StripeProvider;
use Integrations\Adapters\Tests\TestCase;
use Integrations\Contracts\ClassifiesFailures;
use Integrations\Contracts\DeclaresRateLimit;
use Integrations\Contracts\HandlesWebhooks;
use Integrations\Contracts\HasHealthCheck;
use Integrations\Contracts\IdentifiesAuthenticatedUser;
use Integrations\Contracts\IntegrationProvider;
use Integrations\Enums\FailureClass;
use Integrations\Enums\RateLimitWindow;
use Integrations\Models\Integration;
use Integrations\Testing\CreatesIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\InvalidRequestException;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;

class StripeProviderTest extends TestCase
{
    use CreatesIntegration;

    protected function tearDown(): void
    {
        // The authenticated-user test swaps in a fake HTTP client globally;
        // restore the default so it can't leak into other test classes.
        ApiRequestor::setHttpClient(new CurlClient);

        parent::tearDown();
    }

    public function test_implements_required_contracts(): void
    {
        $provider = new StripeProvider;

        $this->assertInstanceOf(IntegrationProvider::class, $provider);
        $this->assertInstanceOf(HandlesWebhooks::class, $provider);
        $this->assertInstanceOf(HasHealthCheck::class, $provider);
        $this->assertInstanceOf(ClassifiesFailures::class, $provider);
        $this->assertInstanceOf(DeclaresRateLimit::class, $provider);
        $this->assertInstanceOf(IdentifiesAuthenticatedUser::class, $provider);
    }

    public function test_default_rate_limit(): void
    {
        $limit = (new StripeProvider)->defaultRateLimit();

        $this->assertSame(100, $limit->limit);
        $this->assertSame(1, $limit->windowSeconds);
        $this->assertSame(RateLimitWindow::Fixed, $limit->window);
    }

    public function test_authenticated_user_maps_the_account(): void
    {
        $integration = $this->createIntegration(
            providerKey: 'stripe',
            providerClass: StripeProvider::class,
            credentials: [
                'api_key' => 'sk_test_abc',
                'webhook_secret' => 'whsec_zzz',
            ],
        );

        $body = (string) json_encode([
            'id' => 'acct_123',
            'object' => 'account',
            'email' => 'owner@acme.com',
            'business_profile' => ['name' => 'Acme Inc'],
        ]);
        ApiRequestor::setHttpClient(new FakeStripeHttpClient($body));

        $user = (new StripeProvider)->authenticatedUser($integration);

        $this->assertSame('acct_123', $user->id);
        $this->assertNull($user->username);
        $this->assertSame('Acme Inc', $user->name);
        $this->assertSame('owner@acme.com', $user->email);
        $this->assertSame('acct_123', $user->raw['id']);
    }

    public function test_classify_failure(): void
    {
        $provider = new StripeProvider;

        // A connection error carries no HTTP status, so the provider maps it
        // explicitly; core's duck-typing can't see it.
        $this->assertSame(FailureClass::Upstream, $provider->classifyFailure(new ApiConnectionException('network down')));

        // Status-bearing Stripe errors map by range via getHttpStatus().
        $this->assertSame(FailureClass::Client, $provider->classifyFailure(InvalidRequestException::factory('bad request', 400)));
        $this->assertSame(FailureClass::Throttle, $provider->classifyFailure(InvalidRequestException::factory('slow down', 429)));
        $this->assertSame(FailureClass::Upstream, $provider->classifyFailure(InvalidRequestException::factory('down', 503)));

        // Non-Stripe exceptions defer to the core classifier.
        $this->assertNull($provider->classifyFailure(new RuntimeException('mystery')));
    }

    public function test_a_stripe_error_without_an_http_status_is_an_unknown_failure(): void
    {
        $this->assertSame(
            FailureClass::Unknown,
            (new StripeProvider)->classifyFailure(InvalidRequestException::factory('no status')),
        );
    }

    public function test_name(): void
    {
        $this->assertSame('Stripe', (new StripeProvider)->name());
    }

    public function test_credential_rules_gate_on_known_stripe_prefixes(): void
    {
        $rules = (new StripeProvider)->credentialRules();

        $this->assertArrayHasKey('api_key', $rules);
        $this->assertArrayHasKey('webhook_secret', $rules);
        $this->assertArrayHasKey('publishable_key', $rules);

        $apiKeyRule = $rules['api_key'];
        $this->assertIsArray($apiKeyRule);
        $this->assertContains('required', $apiKeyRule);
    }

    #[DataProvider('apiKeys')]
    public function test_api_key_must_be_a_secret_key_of_one_account(string $apiKey, bool $accepted): void
    {
        $rules = ['api_key' => (new StripeProvider)->credentialRules()['api_key']];

        $this->assertSame($accepted, Validator::make(['api_key' => $apiKey], $rules)->passes());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function apiKeys(): iterable
    {
        yield 'live key with full access' => ['sk_live_abc', true];
        yield 'test key with full access' => ['sk_test_abc', true];
        yield 'live key with limited permissions' => ['rk_live_abc', true];
        yield 'test key with limited permissions' => ['rk_test_abc', true];
        yield 'publishable key' => ['pk_live_abc', false];
        yield 'organization key' => ['sk_org_live_abc', false];
        yield 'webhook secret' => ['whsec_abc', false];
    }

    public function test_metadata_rules_are_empty(): void
    {
        $this->assertSame([], (new StripeProvider)->metadataRules());
    }

    public function test_data_classes(): void
    {
        $provider = new StripeProvider;

        $this->assertSame(StripeCredentials::class, $provider->credentialDataClass());
        $this->assertSame(StripeMetadata::class, $provider->metadataDataClass());
    }

    public function test_creates_integration_with_typed_credentials(): void
    {
        $integration = $this->createIntegration(
            providerKey: 'stripe',
            providerClass: StripeProvider::class,
            credentials: [
                'api_key' => 'sk_test_abc',
                'webhook_secret' => 'whsec_zzz',
                'publishable_key' => 'pk_test_abc',
            ],
        );

        $this->assertInstanceOf(StripeCredentials::class, $integration->credentials);
        $this->assertSame('sk_test_abc', $integration->credentials->api_key);
        $this->assertSame('whsec_zzz', $integration->credentials->webhook_secret);
        $this->assertSame('pk_test_abc', $integration->credentials->publishable_key);
    }

    public function test_webhook_handlers_is_empty_so_handle_webhook_catches_all_events(): void
    {
        $this->assertSame([], (new StripeProvider)->webhookHandlers());
    }

    public function test_resolve_webhook_event_reads_type_from_payload(): void
    {
        $request = Request::create('/webhook', 'POST', content: (string) json_encode([
            'id' => 'evt_123',
            'type' => 'payment_intent.succeeded',
        ]));

        $this->assertSame('payment_intent.succeeded', (new StripeProvider)->resolveWebhookEvent($request));
    }

    public function test_resolve_webhook_event_returns_null_when_type_is_missing(): void
    {
        $request = Request::create('/webhook', 'POST', content: (string) json_encode(['id' => 'evt_123']));

        $this->assertNull((new StripeProvider)->resolveWebhookEvent($request));
    }

    public function test_resolve_webhook_event_returns_null_for_garbage_payload(): void
    {
        $request = Request::create('/webhook', 'POST', content: 'not-json');

        $this->assertNull((new StripeProvider)->resolveWebhookEvent($request));
    }

    public function test_resolve_webhook_event_returns_null_for_an_empty_type(): void
    {
        $request = Request::create('/webhook', 'POST', content: (string) json_encode(['id' => 'evt_123', 'type' => '']));

        $this->assertNull((new StripeProvider)->resolveWebhookEvent($request));
    }

    public function test_webhook_delivery_id_returns_null_for_an_empty_id(): void
    {
        $request = Request::create('/webhook', 'POST', content: (string) json_encode(['id' => '', 'type' => 'x']));

        $this->assertNull((new StripeProvider)->webhookDeliveryId($request));
    }

    public function test_webhook_delivery_id_reads_id_from_payload(): void
    {
        $request = Request::create('/webhook', 'POST', content: (string) json_encode([
            'id' => 'evt_delivery_1',
            'type' => 'x',
        ]));

        $this->assertSame('evt_delivery_1', (new StripeProvider)->webhookDeliveryId($request));
    }

    public function test_webhook_signature_rejects_when_credentials_are_missing(): void
    {
        // Bypass CreatesIntegration to produce a row with null credentials:
        // the happy-path helper types them and refuses null by design.
        $integration = Integration::create(['provider' => 'stripe', 'name' => 'Stripe']);

        $request = Request::create('/webhook', 'POST', content: '{}');

        $this->assertFalse((new StripeProvider)->verifyWebhookSignature($integration, $request));
    }

    public function test_webhook_signature_rejects_when_header_is_missing(): void
    {
        $integration = $this->createIntegration(
            providerKey: 'stripe',
            providerClass: StripeProvider::class,
            credentials: [
                'api_key' => 'sk_test_abc',
                'webhook_secret' => 'whsec_zzz',
            ],
        );

        $request = Request::create('/webhook', 'POST', content: '{}');

        $this->assertFalse((new StripeProvider)->verifyWebhookSignature($integration, $request));
    }

    public function test_webhook_signature_rejects_when_webhook_secret_is_empty(): void
    {
        $integration = $this->createIntegration(
            providerKey: 'stripe',
            providerClass: StripeProvider::class,
            credentials: [
                'api_key' => 'sk_test_abc',
                'webhook_secret' => 'whsec_zzz',
            ],
        );
        // The credential cast rejects an empty secret read from the database,
        // so the test assigns one to the attribute, which is not validated.
        $integration->credentials = new StripeCredentials(api_key: 'sk_test_abc', webhook_secret: '');

        $payload = (string) json_encode(['id' => 'evt_123', 'type' => 'payment_intent.succeeded']);
        $request = $this->signedWebhookRequest($payload, '', time());

        $this->assertFalse((new StripeProvider)->verifyWebhookSignature($integration, $request));
    }

    public function test_webhook_signature_verifies_a_correctly_signed_payload(): void
    {
        $secret = 'whsec_test_secret';
        $integration = $this->createIntegration(
            providerKey: 'stripe',
            providerClass: StripeProvider::class,
            credentials: [
                'api_key' => 'sk_test_abc',
                'webhook_secret' => $secret,
            ],
        );

        $payload = (string) json_encode(['id' => 'evt_123', 'type' => 'payment_intent.succeeded']);
        $request = $this->signedWebhookRequest($payload, $secret, time());

        $this->assertTrue((new StripeProvider)->verifyWebhookSignature($integration, $request));
    }

    public function test_webhook_signature_rejects_a_tampered_payload(): void
    {
        $secret = 'whsec_test_secret';
        $integration = $this->createIntegration(
            providerKey: 'stripe',
            providerClass: StripeProvider::class,
            credentials: [
                'api_key' => 'sk_test_abc',
                'webhook_secret' => $secret,
            ],
        );

        $payload = (string) json_encode(['id' => 'evt_123', 'type' => 'payment_intent.succeeded']);
        $request = $this->signedWebhookRequest($payload, 'wrong-secret', time());

        $this->assertFalse((new StripeProvider)->verifyWebhookSignature($integration, $request));
    }

    public function test_webhook_signature_rejects_a_timestamp_outside_the_tolerance(): void
    {
        $secret = 'whsec_test_secret';
        $integration = $this->createIntegration(
            providerKey: 'stripe',
            providerClass: StripeProvider::class,
            credentials: [
                'api_key' => 'sk_test_abc',
                'webhook_secret' => $secret,
            ],
        );

        $payload = (string) json_encode(['id' => 'evt_123', 'type' => 'payment_intent.succeeded']);
        $request = $this->signedWebhookRequest($payload, $secret, time() - 600);

        $this->assertFalse((new StripeProvider)->verifyWebhookSignature($integration, $request));
    }

    public function test_webhook_signature_accepts_a_signed_body_that_is_not_json(): void
    {
        $secret = 'whsec_test_secret';
        $integration = $this->createIntegration(
            providerKey: 'stripe',
            providerClass: StripeProvider::class,
            credentials: [
                'api_key' => 'sk_test_abc',
                'webhook_secret' => $secret,
            ],
        );

        $request = $this->signedWebhookRequest('not-json', $secret, time());

        $this->assertTrue((new StripeProvider)->verifyWebhookSignature($integration, $request));
    }

    public function test_webhook_signature_accepts_a_signed_thin_event(): void
    {
        $secret = 'whsec_test_secret';
        $integration = $this->createIntegration(
            providerKey: 'stripe',
            providerClass: StripeProvider::class,
            credentials: [
                'api_key' => 'sk_test_abc',
                'webhook_secret' => $secret,
            ],
        );

        $payload = (string) json_encode([
            'id' => 'evt_test_thin',
            'object' => 'v2.core.event',
            'type' => 'v1.billing.meter.error_report_triggered',
        ]);
        $request = $this->signedWebhookRequest($payload, $secret, time());

        $this->assertTrue((new StripeProvider)->verifyWebhookSignature($integration, $request));
    }

    public function test_handle_webhook_dispatches_stripe_webhook_received_event(): void
    {
        Event::fake();

        $integration = $this->createIntegration(
            providerKey: 'stripe',
            providerClass: StripeProvider::class,
            credentials: [
                'api_key' => 'sk_test_abc',
                'webhook_secret' => 'whsec_zzz',
            ],
        );

        $payload = [
            'id' => 'evt_xyz',
            'type' => 'payment_intent.succeeded',
            'data' => ['object' => ['id' => 'pi_123']],
        ];

        $request = Request::create('/webhook', 'POST', content: (string) json_encode($payload));

        $result = (new StripeProvider)->handleWebhook($integration, $request);

        $this->assertSame(['status' => 'dispatched', 'event' => 'payment_intent.succeeded'], $result);

        Event::assertDispatched(StripeWebhookReceived::class, function (StripeWebhookReceived $event) use ($integration, $payload): bool {
            return $event->integration->is($integration)
                && $event->eventType === 'payment_intent.succeeded'
                && $event->eventId === 'evt_xyz'
                && $event->payload === $payload;
        });
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function payloadsWithoutTypeOrId(): array
    {
        return [
            'an empty object' => ['{}', 'unknown'],
            'no type' => [(string) json_encode(['id' => 'evt_123']), 'unknown'],
            'no id' => [(string) json_encode(['type' => 'payment_intent.succeeded']), 'payment_intent.succeeded'],
            'an empty type' => [(string) json_encode(['id' => 'evt_123', 'type' => '']), 'unknown'],
            'an empty id' => [(string) json_encode(['id' => '', 'type' => 'payment_intent.succeeded']), 'payment_intent.succeeded'],
            'a body that is not JSON' => ['not-json', 'unknown'],
        ];
    }

    #[DataProvider('payloadsWithoutTypeOrId')]
    public function test_handle_webhook_ignores_a_payload_without_type_or_id(string $content, string $event): void
    {
        Event::fake();
        Log::spy();

        $integration = $this->createIntegration(
            providerKey: 'stripe',
            providerClass: StripeProvider::class,
            credentials: [
                'api_key' => 'sk_test_abc',
                'webhook_secret' => 'whsec_zzz',
            ],
        );

        $request = Request::create('/webhook', 'POST', content: $content);

        $result = (new StripeProvider)->handleWebhook($integration, $request);

        $this->assertSame(['status' => 'ignored', 'event' => $event], $result);
        Event::assertNotDispatched(StripeWebhookReceived::class);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => $context['integration_id'] === $integration->id,
        );
    }

    public function test_handle_webhook_dispatches_an_event_whose_type_is_unknown(): void
    {
        Event::fake();

        $integration = $this->createIntegration(
            providerKey: 'stripe',
            providerClass: StripeProvider::class,
            credentials: [
                'api_key' => 'sk_test_abc',
                'webhook_secret' => 'whsec_zzz',
            ],
        );

        $request = Request::create('/webhook', 'POST', content: (string) json_encode(['id' => 'evt_123', 'type' => 'unknown']));

        $result = (new StripeProvider)->handleWebhook($integration, $request);

        $this->assertSame(['status' => 'dispatched', 'event' => 'unknown'], $result);
        Event::assertDispatched(StripeWebhookReceived::class);
    }

    public function test_health_check_returns_false_without_credentials(): void
    {
        $integration = Integration::create(['provider' => 'stripe', 'name' => 'Stripe']);

        $this->assertFalse((new StripeProvider)->healthCheck($integration));
    }

    private function signedWebhookRequest(string $payload, string $secret, int $timestamp): Request
    {
        $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);

        $request = Request::create('/webhook', 'POST', content: $payload);
        $request->headers->set('Stripe-Signature', "t={$timestamp},v1={$signature}");

        return $request;
    }
}

/**
 * Returns a canned body for any Stripe SDK request, so a provider call can be
 * exercised end-to-end without real network I/O. Lives here rather than in a
 * Fixtures/ directory because it's coupled to this file's account test.
 */
class FakeStripeHttpClient implements ClientInterface
{
    public function __construct(private readonly string $body) {}

    /**
     * @param  array<int, string>  $headers
     * @param  array<string, mixed>  $params
     * @return array{0: string, 1: int, 2: array<string, string>}
     */
    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        return [$this->body, 200, []];
    }
}
