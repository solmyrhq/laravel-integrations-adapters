<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Support;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Integrations\Adapters\Zendesk\ZendeskProvider;
use Integrations\Models\Integration;
use Integrations\Testing\CreatesIntegration;
use Psr\Http\Message\RequestInterface;
use Zendesk\API\HttpClient as ZendeskAPI;

/**
 * Creates a Zendesk SDK client whose requests go to a fake handler, and records
 * each request in `$sent`.
 */
trait FakesZendesk
{
    use CreatesIntegration;

    /** @var list<array{request: RequestInterface}> */
    private array $sent = [];

    private function createIntegrationModel(): Integration
    {
        return $this->createIntegration(
            providerKey: 'zendesk',
            providerClass: ZendeskProvider::class,
            credentials: ['email' => 'test@acme.com', 'token' => 'fake-token'],
            metadata: ['subdomain' => 'acme'],
        );
    }

    /**
     * @param  callable(RequestInterface, array<string, mixed>): PromiseInterface  $handler
     */
    private function createMockSdk(callable $handler): ZendeskAPI
    {
        $handlerStack = HandlerStack::create($handler);
        $handlerStack->push(Middleware::history($this->sent));
        $sdk = new ZendeskAPI('acme');
        $sdk->setAuth('basic', ['username' => 'test@acme.com', 'token' => 'fake-token']);
        $sdk->guzzle = new GuzzleClient(['handler' => $handlerStack]);

        return $sdk;
    }

    /**
     * @return array<string, mixed>
     */
    private function fakeTicket(): array
    {
        return [
            'id' => 123,
            'url' => 'https://acme.zendesk.com/api/v2/tickets/123.json',
            'external_id' => null,
            'subject' => 'Test ticket',
            'raw_subject' => 'Test ticket',
            'description' => 'Test ticket description',
            'status' => 'open',
            'type' => null,
            'priority' => null,
            'custom_status_id' => 0,
            'requester_id' => 1,
            'submitter_id' => 1,
            'assignee_id' => null,
            'organization_id' => null,
            'group_id' => 1,
            'brand_id' => null,
            'forum_topic_id' => null,
            'problem_id' => null,
            'created_at' => '2026-01-01T00:00:00Z',
            'updated_at' => '2026-01-01T00:00:00Z',
            'due_at' => null,
            'generated_timestamp' => 1735689600,
            'via' => ['channel' => 'web', 'source' => []],
            'custom_fields' => [],
            'has_incidents' => false,
            'is_public' => true,
            'allow_channelback' => false,
            'allow_attachments' => true,
            'from_messaging_channel' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fakeUser(): array
    {
        return [
            'id' => 456,
            'url' => 'https://acme.zendesk.com/api/v2/users/456.json',
            'name' => 'Test User',
            'email' => 'user@test.com',
            'external_id' => null,
            'active' => true,
            'suspended' => false,
            'verified' => true,
            'role' => 'end-user',
            'role_type' => null,
            'custom_role_id' => null,
            'moderator' => false,
            'ticket_restriction' => 'requested',
            'only_private_comments' => false,
            'restricted_agent' => true,
            'organization_id' => null,
            'default_group_id' => null,
            'phone' => null,
            'shared_phone_number' => null,
            'photo' => null,
            'time_zone' => 'UTC',
            'iana_time_zone' => 'Etc/UTC',
            'locale_id' => 1,
            'locale' => 'en-US',
            'created_at' => '2026-01-01T00:00:00Z',
            'updated_at' => '2026-01-01T00:00:00Z',
            'last_login_at' => null,
            'two_factor_auth_enabled' => null,
            'shared' => false,
            'shared_agent' => false,
            'report_csv' => false,
        ];
    }

    private function jsonResponse(mixed $data, int $status = 200): Response
    {
        $json = json_encode($data);

        return new Response($status, ['Content-Type' => 'application/json'], is_string($json) ? $json : '{}');
    }
}
