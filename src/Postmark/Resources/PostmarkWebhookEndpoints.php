<?php

declare(strict_types=1);

namespace Integrations\Adapters\Postmark\Resources;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Integrations\Adapters\Concerns\ReadsWriteResponses;
use Integrations\Adapters\Postmark\Data\PostmarkWebhookEndpointData;
use Integrations\Adapters\Postmark\Data\PostmarkWebhookEndpointListResponse;
use Integrations\Adapters\Postmark\PostmarkCredentials;
use Integrations\Adapters\Postmark\PostmarkResource;
use RuntimeException;

use function Safe\json_decode;
use function Safe\json_encode;

/**
 * Manage webhook subscriptions registered against this Postmark server.
 * Most setups configure webhooks once via the Postmark dashboard; this
 * resource exists for the cases where you want to programmatically
 * provision them per tenant.
 *
 * Note on `list()`: the SDK's `getWebhookConfigurations()` strips the
 * Triggers/HttpAuth blocks from each entry (a known shape mismatch in
 * `wildbit/postmark-php`), so we go directly to the API for listings to
 * preserve the full record. Single-record fetches (`get()`) use the SDK
 * because that path is not affected.
 */
class PostmarkWebhookEndpoints extends PostmarkResource
{
    use ReadsWriteResponses;

    public function get(int $id): ?PostmarkWebhookEndpointData
    {
        return $this->executeWithErrorHandling(function () use ($id): PostmarkWebhookEndpointData {
            return $this->integration
                ->at("webhooks/{$id}")
                ->as(PostmarkWebhookEndpointData::class)
                ->get(function () use ($id): array {
                    $config = $this->sdk()->getWebhookConfiguration($id);

                    return $this->configToArray($config);
                });
        });
    }

    public function list(?string $messageStream = null): ?PostmarkWebhookEndpointListResponse
    {
        return $this->executeWithErrorHandling(function () use ($messageStream): PostmarkWebhookEndpointListResponse {
            $endpoint = 'webhooks';
            $query = [];
            if ($messageStream !== null) {
                $endpoint = "webhooks?MessageStream={$messageStream}";
                $query = ['MessageStream' => $messageStream];
            }

            return $this->integration
                ->at($endpoint)
                ->as(PostmarkWebhookEndpointListResponse::class)
                ->withData(['MessageStream' => $messageStream])
                ->get(function () use ($query): array {
                    $token = $this->serverToken();

                    $body = Http::withHeaders([
                        'X-Postmark-Server-Token' => $token,
                        'Accept' => 'application/json',
                    ])
                        ->connectTimeout(5)
                        ->timeout(10)
                        ->get('https://api.postmarkapp.com/webhooks', $query)
                        ->throw()
                        ->json();

                    return self::arrayOrEmpty($body);
                });
        });
    }

    public function delete(int $id, ?string $idempotencyKey = null): bool
    {
        return $this->executeWithErrorHandling(function () use ($id, $idempotencyKey): bool {
            $this->integration
                ->at("webhooks/{$id}")
                ->withIdempotencyKey($idempotencyKey)
                ->delete(function () use ($id): bool {
                    $this->sdk()->deleteWebhookConfiguration($id);

                    return true;
                });

            return true;
        }, default: false);
    }

    /**
     * If Postmark creates the webhook but its response cannot be hydrated, this
     * reports a `SchemaDriftException` and returns a webhook with the response's
     * ID and the values that were sent. `original` holds the response. If the ID
     * is missing or invalid, this logs a warning and returns null. Both cases
     * keep the idempotency key.
     *
     * @param  array{Username: string, Password: string}|null  $httpAuth
     * @param  array<int, array{Name: string, Value: string}>|null  $httpHeaders
     * @param  array<string, mixed>|null  $triggers  Postmark's nested triggers shape; pass null to inherit defaults
     */
    public function create(string $url, ?string $messageStream = null, ?array $httpAuth = null, ?array $httpHeaders = null, ?array $triggers = null, ?string $idempotencyKey = null): ?PostmarkWebhookEndpointData
    {
        $stream = $messageStream ?? $this->client->defaultMessageStream();

        return $this->executeWithErrorHandling(function () use ($url, $stream, $httpAuth, $httpHeaders, $triggers, $idempotencyKey): ?PostmarkWebhookEndpointData {
            $payload = array_filter([
                'Url' => $url,
                'MessageStream' => $stream,
                'HttpAuth' => $httpAuth,
                'HttpHeaders' => $httpHeaders,
                'Triggers' => $triggers,
            ], static fn (mixed $value): bool => $value !== null);

            $response = $this->integration
                ->at('webhooks')
                ->withData($payload)
                ->withIdempotencyKey($idempotencyKey)
                ->post(function () use ($payload): array {
                    $body = Http::withHeaders([
                        'X-Postmark-Server-Token' => $this->serverToken(),
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                    ])
                        ->connectTimeout(5)
                        ->timeout(10)
                        ->post('https://api.postmarkapp.com/webhooks', $payload)
                        ->throw()
                        ->json();

                    return self::arrayOrEmpty($body);
                });

            $endpoint = $this->dataFromWrite(PostmarkWebhookEndpointData::class, $response, identifiers: ['ID'], fallbacks: $payload);
            if ($endpoint === null) {
                Log::warning('Postmark created the webhook, but its response does not identify it.', ['message_stream' => $stream]);
            }

            return $endpoint;
        });
    }

    /**
     * @return array<mixed>
     */
    private static function arrayOrEmpty(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return $value;
    }

    private function serverToken(): string
    {
        $credentials = $this->integration->credentials;

        if (! $credentials instanceof PostmarkCredentials) {
            throw new RuntimeException(sprintf(
                'Postmark integration (id=%s): credentials must be %s, got %s.',
                $this->integration->id ?? 'null',
                PostmarkCredentials::class,
                get_debug_type($credentials),
            ));
        }

        return $credentials->server_token;
    }

    /**
     * @return array<string, mixed>
     */
    private function configToArray(object $config): array
    {
        /** @var array<string, mixed> $base */
        $base = get_object_vars($config);

        // Triggers / HttpAuth / HttpHeaders arrive as nested SDK objects
        // (or arrays of objects for HttpHeaders). Flatten them to plain
        // arrays so Spatie Data can populate the matching ?array fields
        // the same way it does on the list() path.
        foreach (['Triggers', 'HttpAuth'] as $field) {
            $value = $base[$field] ?? null;
            if (is_object($value)) {
                $base[$field] = json_decode(json_encode($value), associative: true);
            }
        }

        $headers = $base['HttpHeaders'] ?? null;
        if (is_array($headers)) {
            $normalized = [];
            foreach ($headers as $header) {
                if (is_object($header)) {
                    $normalized[] = json_decode(json_encode($header), associative: true);
                } elseif (is_array($header)) {
                    $normalized[] = $header;
                }
            }
            $base['HttpHeaders'] = $normalized;
        }

        return $base;
    }
}
